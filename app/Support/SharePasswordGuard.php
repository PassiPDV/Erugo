<?php

namespace App\Support;

use App\Models\Share;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Checks share passwords and stops people from guessing them.
 *
 * Only wrong passwords count. Two limits apply:
 *  - per share and visitor: CLIENT_ATTEMPTS wrong tries a minute
 *  - per share in total:    SHARE_ATTEMPTS wrong tries in SHARE_DECAY seconds,
 *                           so guessing from many addresses is slowed too
 *
 * While a limit is reached the password is not checked at all, so even the
 * right one is turned away until the wait is over. The visitor's address is
 * only used, hashed, as a short-lived counter key in the cache; it is never
 * stored anywhere else.
 */
class SharePasswordGuard
{
    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const LOCKED = 'locked';

    public const CLIENT_ATTEMPTS = 10;
    public const CLIENT_DECAY = 60;
    public const SHARE_ATTEMPTS = 100;
    public const SHARE_DECAY = 600;

    /** Seconds until the next try is allowed, after a LOCKED result. */
    public int $retryAfter = 0;

    public function check(Share $share, ?string $password): string
    {
        $clientKey = self::clientKey($share);
        $shareKey = self::shareKey($share);

        if (RateLimiter::tooManyAttempts($clientKey, self::CLIENT_ATTEMPTS)
            || RateLimiter::tooManyAttempts($shareKey, self::SHARE_ATTEMPTS)) {
            $this->retryAfter = max(
                1,
                RateLimiter::availableIn($clientKey),
                RateLimiter::tooManyAttempts($shareKey, self::SHARE_ATTEMPTS) ? RateLimiter::availableIn($shareKey) : 0
            );
            return self::LOCKED;
        }

        if ($password !== null && $password !== '' && Hash::check($password, $share->password)) {
            RateLimiter::clear($clientKey);
            return self::OK;
        }

        RateLimiter::hit($clientKey, self::CLIENT_DECAY);
        RateLimiter::hit($shareKey, self::SHARE_DECAY);
        return self::INVALID;
    }

    private static function clientKey(Share $share): string
    {
        return 'share-password:' . $share->id . ':' . hash('sha256', (string) request()->ip() . '|' . config('app.key'));
    }

    private static function shareKey(Share $share): string
    {
        return 'share-password:' . $share->id;
    }
}
