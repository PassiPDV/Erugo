<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\SharePasswordPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Every new share needs a password, and it has to follow the rules the admin
 * set under System settings > Shares.
 */
class SharePasswordPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    private function setRule(string $key, string $value): void
    {
        Setting::where('key', $key)->update(['value' => $value]);
    }

    private function token(): string
    {
        User::createAccount([
            'name' => 'Uploader',
            'email' => 'uploader@example.com',
            'password' => 'password',
        ], ['active' => true]);

        return $this->postJson('/api/auth/login', [
            'email' => 'uploader@example.com',
            'password' => 'password',
        ])->assertOk()->json('data.access_token');
    }

    public function test_defaults_need_ten_characters_upper_lower_and_number(): void
    {
        $policy = SharePasswordPolicy::current();

        $this->assertSame(10, $policy->minLength);
        $this->assertSame(['min_length', 'uppercase', 'number'], $policy->failures('short'));
        $this->assertSame(['uppercase', 'number'], $policy->failures('longenoughpassword'));
        $this->assertTrue($policy->passes('Sommer2026Abc'));
        // Umlauts count as letters
        $this->assertTrue($policy->passes('Größenwahn12'));
    }

    public function test_admin_settings_change_the_rules(): void
    {
        $this->setRule('share_password_min_length', '6');
        $this->setRule('share_password_require_uppercase', 'false');
        $this->setRule('share_password_require_number', 'false');
        $this->setRule('share_password_require_symbol', 'true');

        $policy = SharePasswordPolicy::current();

        $this->assertSame(['symbol'], $policy->failures('abcdefg'));
        $this->assertTrue($policy->passes('abcde!'));
    }

    public function test_nonsense_minimum_length_is_kept_within_limits(): void
    {
        $this->setRule('share_password_min_length', '1');
        $this->assertSame(4, SharePasswordPolicy::current()->minLength);

        $this->setRule('share_password_min_length', 'abc');
        $this->assertSame(10, SharePasswordPolicy::current()->minLength);

        $this->setRule('share_password_min_length', '9999');
        $this->assertSame(128, SharePasswordPolicy::current()->minLength);
    }

    public function test_web_upload_refuses_a_weak_password(): void
    {
        $token = $this->token();

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/uploads/create-share-from-uploads', [
                'upload_id' => 'x',
                'uploadIds' => ['x'],
                'expiry_date' => now()->addDays(3)->toIso8601String(),
                'password' => 'weak',
                'password_confirm' => 'weak',
            ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('password', $response->json('data.errors'));
        $this->assertStringContainsString('at least 10 characters', $response->json('data.errors.password.0'));
    }

    public function test_web_upload_accepts_a_password_that_follows_the_rules(): void
    {
        $token = $this->token();

        // The upload ids don't exist, so the request fails later on, but not
        // because of the password.
        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/uploads/create-share-from-uploads', [
                'upload_id' => 'x',
                'uploadIds' => ['x'],
                'expiry_date' => now()->addDays(3)->toIso8601String(),
                'password' => 'Sommer2026Abc',
                'password_confirm' => 'Sommer2026Abc',
            ]);

        $this->assertArrayNotHasKey('password', $response->json('data.errors') ?? []);
    }

    public function test_app_api_refuses_a_weak_password(): void
    {
        $token = $this->token();

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/app/v1/uploads/create-share', [
                'upload_ids' => ['x'],
                'password' => 'password',
            ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('password', $response->json('data.errors'));
    }

    public function test_rules_reach_the_web_page_and_the_app_config(): void
    {
        $this->get('/')->assertOk()->assertSee('share_password_min_length', false);

        $token = $this->token();
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/app/v1/config')
            ->assertOk()
            ->assertJsonPath('data.limits.share_password_rules.min_length', 10)
            ->assertJsonPath('data.limits.share_password_rules.require_symbol', false);
    }
}
