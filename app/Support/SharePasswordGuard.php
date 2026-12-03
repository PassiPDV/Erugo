<?php

namespace App\Support;

use App\Models\Share;
use App\Models\SharePasswordLockout;
use App\Services\SettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Checks share passwords and stops people from guessing them.
 *
 * Only wrong passwords count. Admins set the limits (System settings >
 * Shares):
 *  - per visitor: after share_password_max_attempts wrong tries within
 *    share_password_lockout_minutes, that visitor is locked out of this share
 *    for share_password_lockout_minutes
 *  - per share: after share_password_max_attempts_total wrong tries by all
 *    visitors together within share_password_total_window_minutes, the share
 *    is locked for everyone for that time (0 turns this off). This slows
 *    guessing from many addresses.
 *
 * While locked, the password is not checked at all, so even the right one is
 * turned away until the lockout ends. Admins see running lockouts and can lift
 * them (All shares).
 *
 * The visitor's address is never stored: lockouts and counters use a keyed
 * hash of it, which can't be turned back into the address.
 */
class SharePasswordGuard
{
    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const LOCKED = 'locked';

    public const DEFAULTS = [
        'share_password_max_attempts' => 10,
        'share_password_lockout_minutes' => 1,
        'share_password_max_attempts_total' => 100,
        'share_password_total_window_minutes' => 10,
    ];

    /** Seconds until the next try is allowed, after a LOCKED result. */
    public int $retryAfter = 0;

    public function check(Share $share, ?string $password): string
    {
        $rules = self::rules();
        $clientHash = self::clientHash();

        $lockout = SharePasswordLockout::activeFor($share->id, $clientHash);
        if ($lockout) {
            $this->retryAfter = max(1, (int) ceil(Carbon::now()->diffInSeconds($lockout->locked_until, true)));
            return self::LOCKED;
        }

        if ($password !== null && $password !== '' && Hash::check($password, $share->password)) {
            RateLimiter::clear(self::visitorKey($share->id, $clientHash));
            return self::OK;
        }

        $this->countWrongTry($share, $clientHash, $rules);
        return self::INVALID;
    }

    private function countWrongTry(Share $share, string $clientHash, array $rules): void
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

    /** Lifts a lockout and resets its counter, so the visitor starts afresh. */
    public static function lift(SharePasswordLockout $lockout): void
    {
        if ($lockout->scope === SharePasswordLockout::SCOPE_VISITOR && $lockout->client_hash) {
            RateLimiter::clear(self::visitorKey($lockout->share_id, $lockout->client_hash));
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
            $value = $settings->get($key);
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
}
