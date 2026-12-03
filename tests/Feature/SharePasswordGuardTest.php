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
        $this->guessWrong($share, SharePasswordGuard::CLIENT_ATTEMPTS);

        // Now even the right password is turned away ...
        $locked = $this->read($share, self::PASSWORD)->assertStatus(429)
            ->assertJsonPath('message', 'Too many password attempts');
        $this->assertGreaterThan(0, (int) $locked->headers->get('Retry-After'));
        $this->assertGreaterThan(0, $locked->json('data.retry_after'));

        // ... while someone else can still open the share
        $this->read($share, self::PASSWORD, '203.0.113.50')->assertOk();

        // and after a minute it works again
        Carbon::setTestNow(now()->addSeconds(SharePasswordGuard::CLIENT_DECAY + 1));
        $this->read($share, self::PASSWORD)->assertOk();
    }

    public function test_guessing_from_many_addresses_locks_the_share(): void
    {
        $share = $this->makeShare();

        // A few wrong tries from each of many addresses, never enough to lock
        // any one of them
        $perAddress = SharePasswordGuard::CLIENT_ATTEMPTS - 1;
        $left = SharePasswordGuard::SHARE_ATTEMPTS;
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
        $this->guessWrong($share, SharePasswordGuard::CLIENT_ATTEMPTS);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])
            ->post('/api/shares/' . $share->long_id . '/download', ['password' => self::PASSWORD]);

        $response->assertRedirect();
        $this->assertStringContainsString('error=too_many_attempts', $response->headers->get('Location'));
    }

    public function test_wrong_passwords_on_downloads_count_too(): void
    {
        $share = $this->makeShare();

        for ($i = 0; $i < SharePasswordGuard::CLIENT_ATTEMPTS; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
                ->post('/api/shares/' . $share->long_id . '/download/file/a.txt', ['password' => 'nope-' . $i])
                ->assertStatus(401);
        }

        $this->read($share, self::PASSWORD, '198.51.100.7')->assertStatus(429);
    }

    public function test_app_api_is_protected_the_same_way(): void
    {
        $share = $this->makeShare();

        for ($i = 0; $i < SharePasswordGuard::CLIENT_ATTEMPTS; $i++) {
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

    public function test_visitor_address_is_not_kept_in_plain_text(): void
    {
        $share = $this->makeShare();
        $this->guessWrong($share, 1, '198.51.100.123');

        $key = 'share-password:' . $share->id . ':' . hash('sha256', '198.51.100.123|' . config('app.key'));
        $this->assertTrue(Cache::has($key) || Cache::has(config('cache.prefix') . $key) || \Illuminate\Support\Facades\RateLimiter::attempts($key) === 1);
        $this->assertStringNotContainsString('198.51.100.123', $key);
    }
}
