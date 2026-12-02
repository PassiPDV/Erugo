<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Traits\Localizable;
use App\Models\User;
use App\Services\EmailConfigService;
use App\Support\MailLocale;
use Illuminate\Mail\Mailable;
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
        $this->mailableData = $mailableData;
        $this->mailLocale = MailLocale::normalize($locale) ?? $this->resolveLocale();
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
