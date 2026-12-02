<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\View;

/**
 * Translated email subjects, the fallback text under the button, and the
 * choice of translated template.
 *
 * Admin changes always win: a subject or fallback text the admin has edited,
 * or a template customised in Settings > Email templates, is used as it is,
 * in every language. Only the shipped English defaults get translated.
 */
final class MailText
{
    /**
     * The shipped English defaults, as seeded.
     */
    public const DEFAULT_SUBJECTS = [
        'accountCreatedMail.twig' => 'Account Created! Set your password',
        'emailVerificationMail.twig' => 'Verify your email address',
        'liveshareInviteMail.twig' => 'You have been invited to a liveshare',
        'passwordResetMail.twig' => 'Reset your password',
        'reverseShareInviteMail.twig' => 'You have been invited to share files',
        'shareCreatedMail.twig' => 'Files have been shared with you',
        'shareDeletedWarningMail.twig' => 'Your share has been deleted',
        'shareDeletionWarningMail.twig' => 'Your share will be deleted soon',
        'shareDownloadedMail.twig' => 'Your share has been downloaded',
        'shareExpiredWarningMail.twig' => 'Your share has expired',
        'shareExpiryWarningMail.twig' => 'Your share will expire soon',
    ];

    public const DEFAULT_FALLBACK_TEXT = "If you're having trouble with the button above, copy and paste the URL below into your web browser.";

    private const SUBJECTS = [
        'de' => [
            'accountCreatedMail.twig' => 'Konto erstellt! Legen Sie Ihr Passwort fest',
            'emailVerificationMail.twig' => 'Bestätigen Sie Ihre E-Mail-Adresse',
            'liveshareInviteMail.twig' => 'Sie wurden zu einer Liveshare eingeladen',
            'passwordResetMail.twig' => 'Passwort zurücksetzen',
            'reverseShareInviteMail.twig' => 'Sie wurden gebeten, Dateien bereitzustellen',
            'shareCreatedMail.twig' => 'Es wurden Dateien mit Ihnen geteilt',
            'shareDeletedWarningMail.twig' => 'Ihre Freigabe wurde gelöscht',
            'shareDeletionWarningMail.twig' => 'Ihre Freigabe wird bald gelöscht',
            'shareDownloadedMail.twig' => 'Ihre Freigabe wurde heruntergeladen',
            'shareExpiredWarningMail.twig' => 'Ihre Freigabe ist abgelaufen',
            'shareExpiryWarningMail.twig' => 'Ihre Freigabe läuft bald ab',
        ],
        'fr' => [
            'accountCreatedMail.twig' => 'Compte créé ! Définissez votre mot de passe',
            'emailVerificationMail.twig' => 'Vérifiez votre adresse e-mail',
            'liveshareInviteMail.twig' => 'Vous avez été invité(e) à un partage en direct',
            'passwordResetMail.twig' => 'Réinitialisez votre mot de passe',
            'reverseShareInviteMail.twig' => 'On vous invite à envoyer des fichiers',
            'shareCreatedMail.twig' => 'Des fichiers ont été partagés avec vous',
            'shareDeletedWarningMail.twig' => 'Votre partage a été supprimé',
            'shareDeletionWarningMail.twig' => 'Votre partage sera bientôt supprimé',
            'shareDownloadedMail.twig' => 'Votre partage a été téléchargé',
            'shareExpiredWarningMail.twig' => 'Votre partage a expiré',
            'shareExpiryWarningMail.twig' => 'Votre partage expire bientôt',
        ],
        'it' => [
            'accountCreatedMail.twig' => 'Account creato! Imposta la tua password',
            'emailVerificationMail.twig' => 'Verifica il tuo indirizzo email',
            'liveshareInviteMail.twig' => 'Sei stato invitato a una condivisione live',
            'passwordResetMail.twig' => 'Reimposta la tua password',
            'reverseShareInviteMail.twig' => 'Ti è stato chiesto di inviare dei file',
            'shareCreatedMail.twig' => 'Alcuni file sono stati condivisi con te',
            'shareDeletedWarningMail.twig' => 'La tua condivisione è stata eliminata',
            'shareDeletionWarningMail.twig' => 'La tua condivisione sarà eliminata a breve',
            'shareDownloadedMail.twig' => 'La tua condivisione è stata scaricata',
            'shareExpiredWarningMail.twig' => 'La tua condivisione è scaduta',
            'shareExpiryWarningMail.twig' => 'La tua condivisione scadrà a breve',
        ],
        'nl' => [
            'accountCreatedMail.twig' => 'Account aangemaakt! Stel je wachtwoord in',
            'emailVerificationMail.twig' => 'Bevestig je e-mailadres',
            'liveshareInviteMail.twig' => 'Je bent uitgenodigd voor een liveshare',
            'passwordResetMail.twig' => 'Stel je wachtwoord opnieuw in',
            'reverseShareInviteMail.twig' => 'Er wordt gevraagd om bestanden met je te delen',
            'shareCreatedMail.twig' => 'Er zijn bestanden met je gedeeld',
            'shareDeletedWarningMail.twig' => 'Je share is verwijderd',
            'shareDeletionWarningMail.twig' => 'Je share wordt binnenkort verwijderd',
            'shareDownloadedMail.twig' => 'Je share is gedownload',
            'shareExpiredWarningMail.twig' => 'Je share is verlopen',
            'shareExpiryWarningMail.twig' => 'Je share verloopt binnenkort',
        ],
        'pt' => [
            'accountCreatedMail.twig' => 'Conta criada! Defina a sua palavra-passe',
            'emailVerificationMail.twig' => 'Confirme o seu endereço de e-mail',
            'liveshareInviteMail.twig' => 'Foi convidado para uma partilha em direto',
            'passwordResetMail.twig' => 'Redefina a sua palavra-passe',
            'reverseShareInviteMail.twig' => 'Foi-lhe pedido que envie ficheiros',
            'shareCreatedMail.twig' => 'Foram partilhados ficheiros consigo',
            'shareDeletedWarningMail.twig' => 'A sua partilha foi eliminada',
            'shareDeletionWarningMail.twig' => 'A sua partilha será eliminada em breve',
            'shareDownloadedMail.twig' => 'A sua partilha foi transferida',
            'shareExpiredWarningMail.twig' => 'A sua partilha expirou',
            'shareExpiryWarningMail.twig' => 'A sua partilha expira em breve',
        ],
        'pt-BR' => [
            'accountCreatedMail.twig' => 'Conta criada! Defina sua senha',
            'emailVerificationMail.twig' => 'Confirme seu endereço de e-mail',
            'liveshareInviteMail.twig' => 'Você foi convidado para um compartilhamento ao vivo',
            'passwordResetMail.twig' => 'Redefina sua senha',
            'reverseShareInviteMail.twig' => 'Pediram que você envie arquivos',
            'shareCreatedMail.twig' => 'Arquivos foram compartilhados com você',
            'shareDeletedWarningMail.twig' => 'Seu compartilhamento foi excluído',
            'shareDeletionWarningMail.twig' => 'Seu compartilhamento será excluído em breve',
            'shareDownloadedMail.twig' => 'Seu compartilhamento foi baixado',
            'shareExpiredWarningMail.twig' => 'Seu compartilhamento expirou',
            'shareExpiryWarningMail.twig' => 'Seu compartilhamento expira em breve',
        ],
    ];

    private const FALLBACK_TEXT = [
        'de' => 'Falls die Schaltfläche oben nicht funktioniert, kopieren Sie den folgenden Link in die Adresszeile Ihres Browsers.',
        'fr' => "Si le bouton ci-dessus ne fonctionne pas, copiez l'adresse ci-dessous dans votre navigateur.",
        'it' => "Se il pulsante qui sopra non funziona, copia l'indirizzo qui sotto nel tuo browser.",
        'nl' => 'Werkt de knop hierboven niet? Kopieer dan de onderstaande URL naar je webbrowser.',
        'pt' => 'Se o botão acima não funcionar, copie o endereço abaixo para o seu navegador.',
        'pt-BR' => 'Se o botão acima não funcionar, copie o endereço abaixo e cole no seu navegador.',
    ];

    /**
     * The subject for a mail, in the current (mail) locale.
     *
     * @param string $key The template file name used in the settings key, e.g. 'shareCreatedMail.twig'
     */
    public static function subject(string $key): string
    {
        $setting = Setting::where('key', 'email_subject_' . $key)->value('value');
        $default = self::DEFAULT_SUBJECTS[$key] ?? '';

        $isDefault = $setting === null || $setting === '' || $setting === $default;
        if (!$isDefault) {
            return $setting;
        }

        return self::translated(self::SUBJECTS, $key) ?? $default;
    }

    public static function fallbackText(?string $value): ?string
    {
        if ($value !== null && $value !== '' && $value !== self::DEFAULT_FALLBACK_TEXT) {
            return $value;
        }

        $locale = self::locale();

        return self::FALLBACK_TEXT[$locale]
            ?? self::FALLBACK_TEXT[self::baseLanguage($locale)]
            ?? $value
            ?? self::DEFAULT_FALLBACK_TEXT;
    }

    /**
     * The view for a mail template, e.g. 'shareCreatedMail'. A template the
     * admin customised is used as it is; otherwise the translated one, if
     * there is one for the current locale.
     */
    public static function view(string $template): string
    {
        $default = 'emails.' . $template;

        if (file_exists(storage_path('templates/emails/' . $template . '.twig'))) {
            return $default;
        }

        $locale = self::locale();
        foreach (array_unique([$locale, self::baseLanguage($locale)]) as $candidate) {
            if ($candidate === 'en') {
                continue;
            }
            $view = 'emails.i18n.' . $candidate . '.' . $template;
            if (View::exists($view)) {
                return $view;
            }
        }

        return $default;
    }

    private static function translated(array $table, string $key): ?string
    {
        $locale = self::locale();

        return $table[$locale][$key] ?? $table[self::baseLanguage($locale)][$key] ?? null;
    }

    private static function locale(): string
    {
        return MailLocale::normalize(app()->getLocale()) ?? 'en';
    }

    private static function baseLanguage(string $locale): string
    {
        return strtolower(explode('-', $locale)[0]);
    }
}
