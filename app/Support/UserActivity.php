<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Keeps track of when users were last active, signed in and signed out, so
 * admins can see who is online. Online means a request in the last
 * ONLINE_MINUTES minutes and no sign-out since.
 *
 * Admins can also sign a user out everywhere. That uses Erugo's own token
 * version (User::revokeTokens()): every access and refresh token issued
 * before it, web and app alike, stops working.
 */
final class UserActivity
{
    public const ONLINE_MINUTES = 5;

    /** Write last_activity_at at most once per this many seconds per user. */
    private const ACTIVITY_WRITE_INTERVAL = 60;

    /** Token refreshes are not a sign-in and not user activity. */
    private const REFRESH_ROUTES = ['auth.refresh', 'app.auth.refresh'];

    public static function onAuthenticated(Authenticated $event): void
    {
        if (!$event->user instanceof User) {
            return;
        }

        if (self::isRefreshRequest()) {
            return;
        }

        self::touch($event->user);
    }

    /**
     * Signs the user out on every device: all tokens issued so far, access
     * and refresh, stop working at once.
     */
    public static function signOutEverywhere(User $user): void
    {
        $user->revokeTokens();
        self::write($user, ['last_logout_at' => Carbon::now()]);
    }

    public static function onLogin(Login $event): void
    {
        if (!$event->user instanceof User || self::isRefreshRequest()) {
            return;
        }

        self::recordLogin($event->user);
    }

    public static function onLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            self::recordLogout($event->user);
        }
    }

    public static function recordLogin(User $user): void
    {
        $now = Carbon::now();

        // Only that the user is active now: no sign-in history, no IP address
        self::write($user, [
            'last_activity_at' => $now,
            'last_logout_at' => null,
        ] + self::languageUpdate($user));
    }

    public static function recordLogout(User $user): void
    {
        self::write($user, ['last_logout_at' => Carbon::now()]);
    }

    public static function touch(User $user): void
    {
        $changes = self::languageUpdate($user);

        $last = $user->last_activity_at ? Carbon::parse($user->last_activity_at) : null;
        if ($last === null || $last->diffInSeconds(Carbon::now(), true) >= self::ACTIVITY_WRITE_INTERVAL) {
            $changes['last_activity_at'] = Carbon::now();
        }

        if ($changes !== []) {
            self::write($user, $changes);
        }
    }

    public static function isOnline(User $user): bool
    {
        if (!$user->last_activity_at) {
            return false;
        }

        $lastActivity = Carbon::parse($user->last_activity_at);
        if ($lastActivity->lt(Carbon::now()->subMinutes(self::ONLINE_MINUTES))) {
            return false;
        }

        return !$user->last_logout_at || Carbon::parse($user->last_logout_at)->lt($lastActivity);
    }

    /**
     * Writes straight to the table: no model events, and updated_at stays the
     * time the account itself last changed. The loaded model is kept in step
     * so a later save() doesn't see these columns as changed.
     */
    private static function write(User $user, array $changes): void
    {
        if (!$user->getKey()) {
            return;
        }

        try {
            DB::table('users')->where('id', $user->getKey())->update($changes);
            $user->forceFill($changes)->syncOriginalAttributes(array_keys($changes));
        } catch (\Throwable $e) {
            // Activity tracking must never break a request (for example while
            // the migration that adds these columns hasn't run yet).
            report($e);
        }
    }

    /**
     * The language the user is using right now, if the request says so and it
     * differs from what we have stored.
     */
    private static function languageUpdate(User $user): array
    {
        $language = MailLocale::fromRequest(request());

        if ($language === null || $language === $user->language) {
            return [];
        }

        return ['language' => $language];
    }

    private static function isRefreshRequest(): bool
    {
        $route = request()->route();

        return $route !== null && in_array($route->getName(), self::REFRESH_ROUTES, true);
    }
}
