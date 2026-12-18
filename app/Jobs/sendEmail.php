<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Traits\Localizable;
use App\Services\EmailConfigService;
use App\Support\MailLocale;
use Illuminate\Mail\Mailable;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
class sendEmail implements ShouldQueue
{
    use Queueable, Localizable;

    /**
     * Mails to a user about their own shares. They are often sent outside a
     * request (scheduled warnings) or triggered by someone else (a download),
     * so they always use the owner's language.
     */
    private const OWNER_MAILS = [
        \App\Mail\shareDeletedWarningMail::class,
        \App\Mail\shareDeletionWarningMail::class,
        \App\Mail\shareExpiredWarningMail::class,
        \App\Mail\shareExpiryWarningMail::class,
        \App\Mail\shareDownloadedMail::class,
    ];

    public $to;
    public $mailableClass;
    public $mailableData;

    /**
     * The language the mail goes out in, worked out when the mail is queued
     * (while we still know who triggered it). See App\Support\MailLocale.
     */
    public ?string $mailLocale = null;
    /**
     * Create a new job instance.
     */
    public function __construct(String $to, String $mailableClass, $mailableData = [], ?string $locale = null)
    {
        $this->to = $to;
        $this->mailableClass = $mailableClass;
        $this->mailableData = self::withoutSecrets($mailableData);
        $this->mailLocale = MailLocale::normalize($locale) ?? $this->resolveLocale();
    }

    /** User columns no email needs, and that shouldn't sit in the jobs table. */
    private const USER_SECRETS = [
        'password',
        'remember_token',
        'totp_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * The job is stored whole in the jobs table until it runs, and in
     * failed_jobs if it can't be sent. Models inside this list are stored
     * with everything on them, so users are swapped for copies without
     * their password hash, two-factor secrets, or the API token they
     * signed in with.
     */
    private static function withoutSecrets($value)
    {
        if (is_array($value)) {
            return array_map(fn ($item) => self::withoutSecrets($item), $value);
        }

        if (!$value instanceof Model) {
            return $value;
        }

        $copy = $value instanceof User
            ? $value->newFromBuilder(array_diff_key($value->getAttributes(), array_flip(self::USER_SECRETS)))
            : clone $value;

        return $copy->setRelations(array_map(
            fn ($related) => $related instanceof Collection
                ? $related->map(fn ($item) => self::withoutSecrets($item))
                : self::withoutSecrets($related),
            $value->getRelations()
        ));
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // Jobs queued before this version have no language: use the default
        $locale = MailLocale::normalize($this->mailLocale) ?? MailLocale::default();

        // Build the mail inside the locale too, so relative dates worked out in
        // a mail's constructor ("in 3 days") use the mail's language.
        $this->withLocale($locale, function () use ($locale) {
            $emailService = new EmailConfigService();
            $mailer = $emailService->configureMailer();
            $mailable = new $this->mailableClass(...$this->mailableData);
            $mailable = $emailService->configureMailable($mailable);
            $mailable->locale($locale);
            $mailer->to($this->to)->send($mailable);
        });
    }

    private function resolveLocale(): string
    {
        try {
            if (in_array($this->mailableClass, self::OWNER_MAILS, true)) {
                return MailLocale::forUser($this->recipientUser());
            }

            // Anything else: the language of whoever triggered the mail, then
            // the recipient's own language if they have an account here.
            $fromRequest = app()->runningInConsole() && !app()->runningUnitTests()
                ? null
                : MailLocale::fromRequest(request());

            return $fromRequest ?? MailLocale::forUser($this->recipientUser());
        } catch (\Throwable $e) {
            report($e);
            return 'en';
        }
    }

    private function recipientUser(): ?User
    {
        return User::where('email', strtolower(trim($this->to)))->first();
    }
}
