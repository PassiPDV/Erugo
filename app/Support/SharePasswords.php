<?php

namespace App\Support;

use App\Models\Share;
use App\Models\SharePasswordLockout;
use App\Services\SettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Share passwords are checked on public routes, so wrong guesses are counted
 * and guessing is stopped. Only wrong passwords count. Admins set the limits
 * (System settings > Shares):
 *
 *  - per visitor: after share_password_max_attempts wrong tries within
 *    share_password_lockout_minutes, that visitor is locked out of this share
 *    for share_password_lockout_minutes
 *  - per share: after share_password_max_attempts_total wrong tries by all
 *    visitors together within share_password_total_window_minutes, the share
 *    is locked for everyone for that time (0 turns this off). This slows
 *    guessing from many addresses.
 *
 * On top of that, one visitor gets at most ANY_SHARE_ATTEMPTS wrong tries
 * across all shares within ANY_SHARE_WINDOW_SECONDS.
 *
 * While locked, the password is not checked at all, so even the right one is
 * turned away until the lockout ends; otherwise the lock would tell a guesser
 * when they had found it. Admins see running lockouts and can lift them
 * (All shares).
 *
 * The visitor's address is never stored: lockouts and counters use a keyed
 * hash of it, which can't be turned back into the address.
 */
class SharePasswords
{
    public const DEFAULTS = [
        'share_password_max_attempts' => 10,
        'share_password_lockout_minutes' => 1,
        'share_password_max_attempts_total' => 100,
        'share_password_total_window_minutes' => 10,
    ];

    private const ANY_SHARE_ATTEMPTS = 30;
    private const ANY_SHARE_WINDOW_SECONDS = 600;
    private const THUMBNAIL_TOKEN_SECONDS = 6 * 3600;

    public static function tooManyAttempts(Share $share): bool
    {
        return self::activeLockout($share) !== null
            || RateLimiter::tooManyAttempts(self::anyShareKey(self::clientHash()), self::ANY_SHARE_ATTEMPTS);
    }

    /**
     * Check a password and count it if it's wrong. Call tooManyAttempts()
     * first.
     */
    public static function check(Share $share, string $password): bool
    {
        $clientHash = self::clientHash();

        if ($password !== '' && Hash::check($password, $share->password)) {
            // A visitor who got there in the end starts afresh next time
            RateLimiter::clear(self::visitorKey($share->id, $clientHash));
            return true;
        }

        self::countWrongTry($share, $clientHash, self::rules());

        return false;
    }

    /**
     * Seconds until this visitor can try again.
     */
    public static function retryAfter(Share $share): int
    {
        $lockout = self::activeLockout($share);
        $fromLockout = $lockout
            ? (int) ceil(Carbon::now()->diffInSeconds($lockout->locked_until, true))
            : 0;

        $anyShareKey = self::anyShareKey(self::clientHash());
        $fromAnyShare = RateLimiter::tooManyAttempts($anyShareKey, self::ANY_SHARE_ATTEMPTS)
            ? RateLimiter::availableIn($anyShareKey)
            : 0;

        return max(1, $fromLockout, $fromAnyShare);
    }

    /** Lifts a lockout and resets its counter, so the visitor starts afresh. */
    public static function lift(SharePasswordLockout $lockout): void
    {
        if ($lockout->scope === SharePasswordLockout::SCOPE_VISITOR && $lockout->client_hash) {
            RateLimiter::clear(self::visitorKey($lockout->share_id, $lockout->client_hash));
            RateLimiter::clear(self::anyShareKey($lockout->client_hash));
        } else {
            RateLimiter::clear(self::shareKey($lockout->share_id));
        }
        $lockout->delete();
    }

    /** The limits in force, from the admin settings (sane bounds applied). */
    public static function rules(): array
    {
        $settings = app(SettingsService::class);
        $read = function (string $key, int $min, int $max) use ($settings) {
            try {
                $value = $settings->get($key);
            } catch (\Throwable $e) {
                $value = null;
            }
            $value = is_numeric($value) ? (int) $value : self::DEFAULTS[$key];
            return max($min, min($max, $value));
        };

        return [
            'share_password_max_attempts' => $read('share_password_max_attempts', 1, 1000),
            'share_password_lockout_minutes' => $read('share_password_lockout_minutes', 1, 1440),
            'share_password_max_attempts_total' => $read('share_password_max_attempts_total', 0, 100000),
            'share_password_total_window_minutes' => $read('share_password_total_window_minutes', 1, 1440),
        ];
    }

    private static function countWrongTry(Share $share, string $clientHash, array $rules): void
    {
        $visitorKey = self::visitorKey($share->id, $clientHash);
        $visitorWindow = $rules['share_password_lockout_minutes'] * 60;
        $tries = RateLimiter::hit($visitorKey, $visitorWindow);
        if ($tries >= $rules['share_password_max_attempts']) {
            self::lock($share, SharePasswordLockout::SCOPE_VISITOR, $clientHash, $tries, $visitorWindow);
            RateLimiter::clear($visitorKey);
        }

        if ($rules['share_password_max_attempts_total'] > 0) {
            $shareKey = self::shareKey($share->id);
            $shareWindow = $rules['share_password_total_window_minutes'] * 60;
            $total = RateLimiter::hit($shareKey, $shareWindow);
            if ($total >= $rules['share_password_max_attempts_total']) {
                self::lock($share, SharePasswordLockout::SCOPE_SHARE, null, $total, $shareWindow);
                RateLimiter::clear($shareKey);
            }
        }

        RateLimiter::hit(self::anyShareKey($clientHash), self::ANY_SHARE_WINDOW_SECONDS);
    }

    private static function lock(Share $share, string $scope, ?string $clientHash, int $tries, int $seconds): void
    {
        SharePasswordLockout::pruneExpired();
        SharePasswordLockout::create([
            'share_id' => $share->id,
            'scope' => $scope,
            'client_hash' => $clientHash,
            'failed_attempts' => $tries,
            'locked_until' => Carbon::now()->addSeconds($seconds),
        ]);
    }

    private static function activeLockout(Share $share): ?SharePasswordLockout
    {
        try {
            return SharePasswordLockout::activeFor($share->id, self::clientHash());
        } catch (\Throwable $e) {
            // The lockouts table may not exist yet while the migration runs
            report($e);
            return null;
        }
    }

    /**
     * A token that stands in for the password on thumbnail URLs, given out
     * once the password has been checked. It only works for this share, for
     * a few hours, and stops working if the password is changed.
     */
    public static function thumbnailToken(Share $share): string
    {
        $expires = time() + self::THUMBNAIL_TOKEN_SECONDS;

        return $expires . '.' . self::signThumbnailToken($share, $expires);
    }

    public static function checkThumbnailToken(Share $share, string $token): bool
    {
        [$expires, $signature] = array_pad(explode('.', $token, 2), 2, '');

        if (!ctype_digit($expires) || (int) $expires < time()) {
            return false;
        }

        return hash_equals(self::signThumbnailToken($share, (int) $expires), $signature);
    }

    private static function signThumbnailToken(Share $share, int $expires): string
    {
        return hash_hmac('sha256', 'share-thumb|' . $share->id . '|' . $share->password . '|' . $expires, config('app.key'));
    }

    private static function clientHash(): string
    {
        return hash('sha256', (string) request()->ip() . '|' . config('app.key'));
    }

    private static function visitorKey(int $shareId, string $clientHash): string
    {
        return 'share-password:' . $shareId . ':' . $clientHash;
    }

    private static function shareKey(int $shareId): string
    {
        return 'share-password:' . $shareId;
    }

    private static function anyShareKey(string $clientHash): string
    {
        return 'share-password-any:' . $clientHash;
    }
}
