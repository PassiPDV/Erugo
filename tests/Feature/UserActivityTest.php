<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

use Illuminate\Support\Facades\Schema;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * Admins can see who is online, when users were last active and when and
 * from where they last signed in.
 */
class UserActivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Each request in a real app starts with no signed-in user and no token.
     * In tests the app lives on between requests, so reset both.
     */
    private function freshAuth(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt.manager');
    }

    private function makeUser(string $email, bool $admin = false): User
    {
        return User::createAccount([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ], ['active' => true, 'admin' => $admin]);
    }

    private function login(string $email): \Illuminate\Testing\TestResponse
    {
        $response = $this->postJson('/api/auth/login', [
            'email' => $email,
            'password' => 'password',
        ], ['REMOTE_ADDR' => '203.0.113.7'])->assertOk();

        // A fresh guard for the next request, as in a real app
        $this->freshAuth();

        return $response;
    }

    private function usersAsAdmin(string $adminToken): array
    {
        $this->freshAuth();

        return $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson('/api/users')
            ->assertOk()
            ->json('data.users');
    }

    private function find(array $users, string $email): array
    {
        return collect($users)->firstWhere('email', $email);
    }

    public function test_sign_in_is_recorded_and_user_shows_as_online(): void
    {
        $this->makeUser('admin@example.com', true);
        $this->makeUser('bob@example.com');

        $adminToken = $this->login('admin@example.com')->json('data.access_token');
        $this->login('bob@example.com');

        $bob = $this->find($this->usersAsAdmin($adminToken), 'bob@example.com');

        $this->assertTrue($bob['is_online']);
        $this->assertNotNull($bob['last_activity_at']);
    }

    public function test_no_sign_in_history_or_ip_address_is_stored(): void
    {
        $this->makeUser('admin@example.com', true);
        $this->makeUser('bob@example.com');

        $adminToken = $this->login('admin@example.com')->json('data.access_token');
        $this->login('bob@example.com');

        // Not in what admins see ...
        $users = $this->usersAsAdmin($adminToken);
        $bob = $this->find($users, 'bob@example.com');
        $this->assertArrayNotHasKey('last_login_at', $bob);
        $this->assertArrayNotHasKey('last_login_ip', $bob);
        $this->assertStringNotContainsString('203.0.113.7', json_encode($users));

        // ... and not in the database at all
        $this->assertFalse(Schema::hasColumn('users', 'last_login_at'));
        $this->assertFalse(Schema::hasColumn('users', 'last_login_ip'));
        $row = (array) DB::table('users')->where('email', 'bob@example.com')->first();
        $this->assertStringNotContainsString('203.0.113.7', json_encode($row));
    }

    public function test_upgrade_removes_previously_stored_sign_in_data(): void
    {
        // An install that ran an earlier build of this change has the columns
        Schema::table('users', function ($table) {
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
        });
        $bob = $this->makeUser('bob@example.com');
        DB::table('users')->where('id', $bob->id)->update(['last_login_at' => now(), 'last_login_ip' => '203.0.113.7']);

        $migration = require database_path('migrations/2026_12_02_000000_drop_login_tracking_from_users_table.php');
        $migration->up();

        $this->assertFalse(Schema::hasColumn('users', 'last_login_at'));
        $this->assertFalse(Schema::hasColumn('users', 'last_login_ip'));
        $this->assertStringNotContainsString('203.0.113.7', json_encode((array) DB::table('users')->where('id', $bob->id)->first()));

        // Running it again (fresh installs never had the columns) is harmless
        $migration->up();
    }

    public function test_user_who_never_signed_in_is_offline(): void
    {
        $this->makeUser('admin@example.com', true);
        $this->makeUser('carol@example.com');

        $adminToken = $this->login('admin@example.com')->json('data.access_token');
        $carol = $this->find($this->usersAsAdmin($adminToken), 'carol@example.com');

        $this->assertFalse($carol['is_online']);
        $this->assertNull($carol['last_activity_at']);
    }

    public function test_user_goes_offline_after_five_quiet_minutes(): void
    {
        $this->makeUser('admin@example.com', true);
        $this->makeUser('bob@example.com');
        $this->login('bob@example.com');

        Carbon::setTestNow(now()->addMinutes(6));

        $adminToken = $this->login('admin@example.com')->json('data.access_token');
        $bob = $this->find($this->usersAsAdmin($adminToken), 'bob@example.com');

        $this->assertFalse($bob['is_online']);
    }

    public function test_signing_out_takes_the_user_offline(): void
    {
        $this->makeUser('admin@example.com', true);
        $this->makeUser('bob@example.com');
        $bobToken = $this->login('bob@example.com')->json('data.access_token');

        Carbon::setTestNow(now()->addSeconds(5));
        $this->withHeader('Authorization', 'Bearer ' . $bobToken)->postJson('/api/auth/logout')->assertOk();
        $this->freshAuth();

        $adminToken = $this->login('admin@example.com')->json('data.access_token');
        $bob = $this->find($this->usersAsAdmin($adminToken), 'bob@example.com');

        $this->assertFalse($bob['is_online']);
        $this->assertNotNull($bob['last_activity_at']);
    }

    public function test_token_refresh_is_not_a_new_sign_in(): void
    {
        $bob = $this->makeUser('bob@example.com');
        $this->login('bob@example.com');
        $firstActivity = $bob->fresh()->last_activity_at;

        // A token refresh signs the user in again internally (Auth::login),
        // which must not count as a new sign-in.
        Carbon::setTestNow(now()->addMinutes(10));
        $request = Request::create('/api/auth/refresh', 'POST');
        $route = (new Route('POST', 'api/auth/refresh', []))->name('auth.refresh');
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        event(new Login('api', $bob->fresh(), false));

        $this->assertTrue($firstActivity->equalTo($bob->fresh()->last_activity_at));
    }

    public function test_activity_is_only_for_admins(): void
    {
        $this->makeUser('bob@example.com');
        $bobToken = $this->login('bob@example.com')->json('data.access_token');

        $this->withHeader('Authorization', 'Bearer ' . $bobToken)->getJson('/api/users')->assertForbidden();

        $this->freshAuth();
        $profile = $this->withHeader('Authorization', 'Bearer ' . $bobToken)->getJson('/api/users/me')->assertOk()->json();
        $this->assertStringNotContainsString('203.0.113.7', json_encode($profile));
    }

    public function test_language_in_use_is_remembered(): void
    {
        $bob = $this->makeUser('bob@example.com');
        $bobToken = $this->login('bob@example.com')->json('data.access_token');

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $bobToken,
            'X-Erugo-Locale' => 'de-DE',
        ])->getJson('/api/users/me')->assertOk();

        $this->assertSame('de', $bob->fresh()->language);
    }

    public function test_admin_can_sign_a_user_out_everywhere(): void
    {
        $this->makeUser('admin@example.com', true);
        $bob = $this->makeUser('bob@example.com');

        $bobLogin = $this->login('bob@example.com');
        $bobToken = $bobLogin->json('data.access_token');
        $bobRefresh = $bobLogin->getCookie('refresh_token', false)?->getValue();
        $this->assertNotEmpty($bobRefresh);

        $adminToken = $this->login('admin@example.com')->json('data.access_token');

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/users/' . $bob->id . '/sign-out')
            ->assertOk()
            ->assertJsonPath('data.user.is_online', false);
        $this->freshAuth();

        // The access token Bob still holds no longer works ...
        $this->withHeader('Authorization', 'Bearer ' . $bobToken)->getJson('/api/users/me')->assertUnauthorized();
        $this->freshAuth();

        // ... nor does his refresh token
        $this->flushHeaders();
        $this->withUnencryptedCookie('refresh_token', $bobRefresh)->postJson('/api/auth/refresh')->assertUnauthorized();
        $this->freshAuth();

        // He shows as offline, and can simply sign in again
        $this->assertFalse($this->find($this->usersAsAdmin($adminToken), 'bob@example.com')['is_online']);
        $newToken = $this->login('bob@example.com')->json('data.access_token');
        $this->withHeader('Authorization', 'Bearer ' . $newToken)->getJson('/api/users/me')->assertOk();
    }

    public function test_signing_out_one_user_leaves_others_signed_in(): void
    {
        $this->makeUser('admin@example.com', true);
        $bob = $this->makeUser('bob@example.com');
        $this->makeUser('carol@example.com');

        $carolToken = $this->login('carol@example.com')->json('data.access_token');
        $adminToken = $this->login('admin@example.com')->json('data.access_token');

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)->postJson('/api/users/' . $bob->id . '/sign-out')->assertOk();
        $this->freshAuth();

        $this->withHeader('Authorization', 'Bearer ' . $carolToken)->getJson('/api/users/me')->assertOk();
    }

    public function test_app_tokens_are_signed_out_too(): void
    {
        $this->makeUser('admin@example.com', true);
        $bob = $this->makeUser('bob@example.com');

        $app = $this->postJson('/api/app/v1/auth/login', [
            'email' => 'bob@example.com',
            'password' => 'password',
        ])->assertOk();
        $this->freshAuth();

        $adminToken = $this->login('admin@example.com')->json('data.access_token');
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)->postJson('/api/users/' . $bob->id . '/sign-out')->assertOk();
        $this->freshAuth();

        $this->flushHeaders();
        $refresh = $app->json('data.refresh_token') ?? $app->json('data.tokens.refresh_token');
        $this->assertNotEmpty($refresh, 'app login returned no refresh token');
        $this->postJson('/api/app/v1/auth/refresh', ['refresh_token' => $refresh])->assertUnauthorized();
    }

    public function test_only_admins_can_sign_users_out_and_not_themselves(): void
    {
        $admin = $this->makeUser('admin@example.com', true);
        $bob = $this->makeUser('bob@example.com');
        $carol = $this->makeUser('carol@example.com');

        $bobToken = $this->login('bob@example.com')->json('data.access_token');
        $this->withHeader('Authorization', 'Bearer ' . $bobToken)->postJson('/api/users/' . $carol->id . '/sign-out')->assertForbidden();
        $this->freshAuth();

        $adminToken = $this->login('admin@example.com')->json('data.access_token');
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)->postJson('/api/users/' . $admin->id . '/sign-out')->assertStatus(422);
        $this->freshAuth();

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)->postJson('/api/users/99999/sign-out')->assertNotFound();
    }
}
