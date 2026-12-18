<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Works out which language an email goes out in.
 *
 * - Mails someone triggers for somebody else (share notifications, reverse
 *   share and live share invites, new accounts) use the language the sender
 *   has Erugo open in. The web app sends it with every API call as the
 *   X-Erugo-Locale header.
 * - Mails to a user about their own account or shares use that user's
 *   language: the one they last used Erugo in.
 * - Anything else falls back to the default language set by the admin.
 */
final class MailLocale
{
    public const HEADER = 'X-Erugo-Locale';

    public const SUPPORTED = ['en', 'de', 'fr', 'it', 'nl', 'pt', 'pt-BR'];

    /**
     * 'de-DE' -> 'de', 'pt-br' -> 'pt-BR', 'pt-PT' -> 'pt', unknown -> null.
     */
    public static function normalize(?string $locale): ?string
    {
        if ($locale === null) {
            return null;
        }

        $locale = str_replace('_', '-', trim($locale));
        if ($locale === '' || strlen($locale) > 15) {
            return null;
        }

        foreach (self::SUPPORTED as $supported) {
            if (strcasecmp($supported, $locale) === 0) {
                return $supported;
            }
        }

        $language = strtolower(explode('-', $locale)[0]);

        return in_array($language, self::SUPPORTED, true) ? $language : null;
    }

    public static function fromRequest(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }

        return self::normalize($request->header(self::HEADER));
    }

    public static function default(): string
    {
        try {
            $value = Setting::where('key', 'default_language')->value('value');
        } catch (\Throwable $e) {
            $value = null;
        }

        return self::normalize($value) ?? 'en';
    }

    /**
     * The language of whoever triggered the current request.
     */
    public static function current(): string
    {
        $fromRequest = app()->runningInConsole() && !app()->runningUnitTests()
            ? null
            : self::fromRequest(request());

        return $fromRequest ?? self::default();
    }

    /**
     * The language a mail to this user should use.
     */
    public static function forUser(?User $user): string
    {
        return self::normalize($user?->language) ?? self::default();
    }
}
