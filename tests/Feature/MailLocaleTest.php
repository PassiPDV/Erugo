<?php

namespace Tests\Feature;

use App\Jobs\sendEmail;
use App\Mail\shareCreatedMail;
use App\Mail\shareExpiryWarningMail;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use App\Support\MailLocale;
use App\Support\MailText;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Traits\Localizable;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Emails go out in the sender's language (mails to others) or in the
 * recipient user's language (mails about their own shares). Admin edits to
 * subjects and templates always win.
 */
class MailLocaleTest extends TestCase
{
    use RefreshDatabase, Localizable;

    private array $customTemplates = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    protected function tearDown(): void
    {
        foreach ($this->customTemplates as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function owner(?string $language = null): User
    {
        $user = User::createAccount([
            'name' => 'Alice Sender',
            'email' => 'alice' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true]);
        $user->forceFill(['language' => $language])->save();

        return $user;
    }

    private function share(User $owner): Share
    {
        $share = Share::create([
            'user_id' => $owner->id,
            'name' => 'Quarterly report',
            'path' => 'test/' . uniqid(),
            'long_id' => 'share-' . uniqid(),
            'size' => 10,
            'file_count' => 2,
            'expires_at' => Carbon::now()->addDays(3),
            'status' => 'ready',
        ]);
        return $share;
    }

    private function render(string $locale, callable $makeMail): array
    {
        return $this->withLocale($locale, function () use ($makeMail, $locale) {
            $mail = $makeMail();
            $mail->locale($locale);

            return [$mail->envelope()->subject, $mail->render()];
        });
    }

    public function test_locale_names_are_normalised(): void
    {
        $this->assertSame('de', MailLocale::normalize('de-DE'));
        $this->assertSame('de', MailLocale::normalize('DE'));
        $this->assertSame('pt-BR', MailLocale::normalize('pt_br'));
        $this->assertSame('pt', MailLocale::normalize('pt-PT'));
        $this->assertNull(MailLocale::normalize('xx'));
        $this->assertNull(MailLocale::normalize(''));
    }

    public function test_share_mail_is_rendered_in_german(): void
    {
        $owner = $this->owner();
        $share = $this->share($owner);

        [$subject, $html] = $this->render('de', fn () => new shareCreatedMail($owner, $share, ['name' => 'Bob Empfänger', 'email' => 'bob@example.com']));

        $this->assertSame('Es wurden Dateien mit Ihnen geteilt', $subject);
        $this->assertStringContainsString('Hallo Bob', $html);
        // The share counts its files itself; this one has none on disk
        $this->assertMatchesRegularExpression('/\d+ Dateien mit Ihnen geteilt/', $html);
        $this->assertStringContainsString('Dateien herunterladen', $html);
        $this->assertStringContainsString('/shares/' . $share->long_id, $html);
        $this->assertStringContainsString('kopieren Sie den folgenden Link', $html);
    }

    public function test_english_stays_as_shipped(): void
    {
        $owner = $this->owner();
        $share = $this->share($owner);

        [$subject, $html] = $this->render('en', fn () => new shareCreatedMail($owner, $share, ['name' => 'Bob', 'email' => 'bob@example.com']));

        $this->assertSame('Files have been shared with you', $subject);
        $this->assertStringContainsString('Hi Bob', $html);
    }

    public function test_relative_dates_follow_the_mail_language(): void
    {
        $owner = $this->owner('de');
        $share = $this->share($owner);

        [, $html] = $this->render('de', fn () => new shareExpiryWarningMail($share));

        $this->assertStringContainsString('läuft in', $html);
        $this->assertMatchesRegularExpression('/in [23] Tagen/', $html);
    }

    public function test_admin_subject_wins_over_translation(): void
    {
        Setting::where('key', 'email_subject_shareCreatedMail.twig')->update(['value' => 'Neue Dateien von Passi']);
        $owner = $this->owner();
        $share = $this->share($owner);

        [$subject] = $this->render('fr', fn () => new shareCreatedMail($owner, $share, ['name' => 'Bob', 'email' => 'bob@example.com']));

        $this->assertSame('Neue Dateien von Passi', $subject);
    }

    public function test_customised_template_wins_over_translation(): void
    {
        $dir = storage_path('templates/emails');
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $file = $dir . '/shareCreatedMail.twig';
        $this->assertFileDoesNotExist($file, 'test would overwrite a real custom template');
        file_put_contents($file, "{% extends 'emails/layout' %}{% block content %}EIGENE VORLAGE{% endblock %}");
        $this->customTemplates[] = $file;

        $this->withLocale('de', function () {
            $this->assertSame('emails.shareCreatedMail', MailText::view('shareCreatedMail'));
        });
    }

    public function test_every_template_has_every_translation_and_renders(): void
    {
        $owner = $this->owner();
        $share = $this->share($owner);

        foreach (['de', 'fr', 'it', 'nl', 'pt', 'pt-BR'] as $locale) {
            $this->withLocale($locale, function () use ($locale) {
                foreach (array_keys(MailText::DEFAULT_SUBJECTS) as $key) {
                    $template = str_replace('.twig', '', $key);
                    if ($template === 'reverseShareInviteMail') {
                        $template = 'reverseShareInviteMailV2';
                    }
                    $this->assertNotSame('emails.' . $template, MailText::view($template), "$locale/$template has no translation");
                    $this->assertNotSame(MailText::DEFAULT_SUBJECTS[$key], MailText::subject($key), "$locale/$key subject");
                }
            });

            [, $html] = $this->render($locale, fn () => new shareExpiryWarningMail($share));
            $this->assertStringContainsString($share->long_id, $html);
        }
    }

    public function test_mails_follow_the_senders_language(): void
    {
        $this->app['request']->headers->set('X-Erugo-Locale', 'nl');

        $job = new sendEmail('bob@example.com', shareCreatedMail::class, []);

        $this->assertSame('nl', $job->mailLocale);
    }

    public function test_mails_to_owners_use_their_language(): void
    {
        Setting::where('key', 'default_language')->update(['value' => 'fr']);

        $this->assertSame('it', MailLocale::forUser($this->owner('it')));
        $this->assertSame('fr', MailLocale::forUser($this->owner(null)));
    }
}
