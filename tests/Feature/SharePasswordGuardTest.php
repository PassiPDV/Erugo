<?php

namespace Tests\Feature;

use App\Models\Share;
use App\Models\User;
use App\Support\SharePasswordGuard;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Share passwords can't be guessed: after too many wrong tries from one
 * visitor, or on one share in total, further tries are turned away for a
 * while, even with the right password.
 */
class SharePasswordGuardTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Horse-7';

    // The defaults admins get out of the box
    private const VISITOR_TRIES = 10;
    private const VISITOR_MINUTES = 1;
    private const SHARE_TRIES = 100;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeShare(): Share
    {
        $owner = User::createAccount([
            'name' => 'Alice',
            'email' => 'alice' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true]);

        return Share::create([
            'user_id' => $owner->id,
            'name' => 'Secret',
            'description' => '',
            'path' => 'guard-test/' . uniqid(),
            'long_id' => 'share-' . uniqid(),
            'size' => 0,
            'file_count' => 0,
            'download_limit' => null,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
            'password' => Hash::make(self::PASSWORD),
        ]);
    }

    private function read(Share $share, string $password, string $ip = '198.51.100.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeader('X-Share-Password', $password)
            ->getJson('/api/shares/' . $share->long_id);
    }

    private function guessWrong(Share $share, int $times, string $ip = '198.51.100.1'): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->read($share, 'wrong-' . $i, $ip)->assertStatus(401);
        }
    }

    public function test_right_password_works_and_a_few_mistakes_are_fine(): void
    {
        $share = $this->makeShare();

        $this->guessWrong($share, 3);
        $this->read($share, self::PASSWORD)->assertOk()->assertJsonPath('data.share.name', 'Secret');
    }

    public function test_too_many_wrong_passwords_lock_the_visitor_out(): void
    {
        $share = $this->makeShare();
        $this->guessWrong($share, self::VISITOR_TRIES);

        // Now even the right password is turned away ...
        $locked = $this->read($share, self::PASSWORD)->assertStatus(429)
            ->assertJsonPath('message', 'Too many password attempts');
        $this->assertGreaterThan(0, (int) $locked->headers->get('Retry-After'));
        $this->assertGreaterThan(0, $locked->json('data.retry_after'));

        // ... while someone else can still open the share
        $this->read($share, self::PASSWORD, '203.0.113.50')->assertOk();

        // and after a minute it works again
        Carbon::setTestNow(now()->addSeconds(self::VISITOR_MINUTES * 60 + 1));
        $this->read($share, self::PASSWORD)->assertOk();
    }

    public function test_guessing_from_many_addresses_locks_the_share(): void
    {
        $share = $this->makeShare();

        // A few wrong tries from each of many addresses, never enough to lock
        // any one of them
        $perAddress = self::VISITOR_TRIES - 1;
        $left = self::SHARE_TRIES;
        for ($a = 0; $left > 0; $a++) {
            $tries = min($perAddress, $left);
            $this->guessWrong($share, $tries, '10.0.' . intdiv($a, 250) . '.' . ($a % 250 + 1));
            $left -= $tries;
        }

        $this->read($share, self::PASSWORD, '203.0.113.99')->assertStatus(429);

        // Other shares are not affected
        $other = $this->makeShare();
        $this->read($other, self::PASSWORD, '203.0.113.99')->assertOk();
    }

    public function test_download_form_reports_the_lockout(): void
    {
        $share = $this->makeShare();
        $this->guessWrong($share, self::VISITOR_TRIES);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])
            ->post('/api/shares/' . $share->long_id . '/download', ['password' => self::PASSWORD]);

        $response->assertRedirect();
        $this->assertStringContainsString('error=too_many_attempts', $response->headers->get('Location'));
    }

    public function test_wrong_passwords_on_downloads_count_too(): void
    {
        $share = $this->makeShare();

        for ($i = 0; $i < self::VISITOR_TRIES; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
                ->post('/api/shares/' . $share->long_id . '/download/file/a.txt', ['password' => 'nope-' . $i])
                ->assertStatus(401);
        }

        $this->read($share, self::PASSWORD, '198.51.100.7')->assertStatus(429);
    }

    public function test_app_api_is_protected_the_same_way(): void
    {
        $share = $this->makeShare();

        for ($i = 0; $i < self::VISITOR_TRIES; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
                ->withHeader('X-Share-Password', 'nope-' . $i)
                ->getJson('/api/app/v1/shares/' . $share->long_id)
                ->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->withHeader('X-Share-Password', self::PASSWORD)
            ->getJson('/api/app/v1/shares/' . $share->long_id)
            ->assertStatus(429)
            ->assertJsonPath('code', 'SHARE_PASSWORD_LOCKED');
    }

    private function setRules(array $rules): void
    {
        foreach ($rules as $key => $value) {
            \App\Models\Setting::where('key', $key)->update(['value' => (string) $value]);
        }
        app(\App\Services\SettingsService::class)->clearCache();
    }

    private function admin(): User
    {
        return User::factory()->create(['admin' => true]);
    }

    public function test_admins_set_how_many_tries_and_how_long_the_lockout_lasts(): void
    {
        $this->setRules(['share_password_max_attempts' => 3, 'share_password_lockout_minutes' => 5]);
        $share = $this->makeShare();

        $this->guessWrong($share, 3);
        $locked = $this->read($share, self::PASSWORD)->assertStatus(429);
        $this->assertEqualsWithDelta(300, $locked->json('data.retry_after'), 2);

        Carbon::setTestNow(now()->addMinutes(4));
        $this->read($share, self::PASSWORD)->assertStatus(429);

        Carbon::setTestNow(now()->addMinutes(1)->addSecond());
        $this->read($share, self::PASSWORD)->assertOk();
    }

    public function test_the_share_wide_limit_can_be_turned_off(): void
    {
        $this->setRules(['share_password_max_attempts_total' => 0, 'share_password_max_attempts' => 5]);
        $share = $this->makeShare();

        for ($a = 1; $a <= 30; $a++) {
            $this->guessWrong($share, 4, '10.1.0.' . $a);
        }

        $this->read($share, self::PASSWORD, '203.0.113.99')->assertOk();
        $this->assertSame(0, \App\Models\SharePasswordLockout::count());
    }

    public function test_admins_see_running_lockouts_without_ip_addresses(): void
    {
        $share = $this->makeShare();
        $this->guessWrong($share, self::VISITOR_TRIES, '198.51.100.123');

        $response = $this->actingAs($this->admin(), 'sanctum')->getJson('/api/shares/password-lockouts')->assertOk();

        $this->assertCount(1, $response->json('data.lockouts'));
        $this->assertSame('visitor', $response->json('data.lockouts.0.scope'));
        $this->assertSame(self::VISITOR_TRIES, $response->json('data.lockouts.0.failed_attempts'));
        $this->assertSame($share->long_id, $response->json('data.lockouts.0.share.long_id'));
        $this->assertNotNull($response->json('data.lockouts.0.locked_until'));
        $this->assertSame(self::VISITOR_TRIES, $response->json('data.rules.share_password_max_attempts'));

        $this->assertStringNotContainsString('198.51.100.123', $response->getContent());
        $this->assertStringNotContainsString('client_hash', $response->getContent());
        $row = (array) \Illuminate\Support\Facades\DB::table('share_password_lockouts')->first();
        $this->assertStringNotContainsString('198.51.100.123', json_encode($row));
    }

    public function test_admins_can_lift_a_lockout(): void
    {
        $share = $this->makeShare();
        $this->guessWrong($share, self::VISITOR_TRIES);
        $this->read($share, self::PASSWORD)->assertStatus(429);

        $admin = $this->admin();
        $id = $this->actingAs($admin, 'sanctum')->getJson('/api/shares/password-lockouts')->json('data.lockouts.0.id');
        $this->actingAs($admin, 'sanctum')->deleteJson('/api/shares/password-lockouts/' . $id)->assertOk();

        // The visitor gets in again and starts with a fresh count
        $this->read($share, self::PASSWORD)->assertOk();
        $this->guessWrong($share, self::VISITOR_TRIES - 1);
        $this->read($share, self::PASSWORD)->assertOk();

        $this->actingAs($admin, 'sanctum')->deleteJson('/api/shares/password-lockouts/' . $id)->assertNotFound();
    }

    public function test_only_admins_see_and_lift_lockouts(): void
    {
        $share = $this->makeShare();
        $this->guessWrong($share, self::VISITOR_TRIES);
        $user = User::factory()->create(['admin' => false]);

        $this->getJson('/api/shares/password-lockouts')->assertStatus(401);
        $this->assertContains($this->actingAs($user, 'sanctum')->getJson('/api/shares/password-lockouts')->status(), [401, 403]);
        $id = \App\Models\SharePasswordLockout::first()->id;
        $this->assertContains($this->actingAs($user, 'sanctum')->deleteJson('/api/shares/password-lockouts/' . $id)->status(), [401, 403]);
        $this->assertSame(1, \App\Models\SharePasswordLockout::count());
    }

    public function test_lockouts_are_only_kept_while_they_run(): void
    {
        $share = $this->makeShare();
        $this->guessWrong($share, self::VISITOR_TRIES);
        $this->assertSame(1, \App\Models\SharePasswordLockout::count());

        Carbon::setTestNow(now()->addMinutes(self::VISITOR_MINUTES)->addSecond());
        $this->actingAs($this->admin(), 'sanctum')->getJson('/api/shares/password-lockouts')
            ->assertOk()->assertJsonCount(0, 'data.lockouts');
        $this->assertSame(0, \App\Models\SharePasswordLockout::count());
    }

    public function test_deleting_a_share_removes_its_lockouts(): void
    {
        $share = $this->makeShare();
        $this->guessWrong($share, self::VISITOR_TRIES);

        $share->files()->delete();
        $share->delete();

        $this->assertSame(0, \App\Models\SharePasswordLockout::count());
    }
}
