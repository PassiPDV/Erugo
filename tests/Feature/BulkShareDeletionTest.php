<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Admins can delete several shares at once from "All shares", either by
 * putting them into pending deletion (reversible) or by removing their files
 * right away to free disk space.
 */
class BulkShareDeletionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/shares/bulk-delete';

    private array $folders = [];

    protected function setUp(): void
    {
        parent::setUp();
        Setting::updateOrCreate(
            ['key' => 'emails_share_deleted_enabled'],
            ['value' => '0', 'group' => 'emails']
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->folders as $folder) {
            File::deleteDirectory($folder);
        }
        parent::tearDown();
    }

    private function makeUser(bool $admin = false): User
    {
        return User::factory()->create(['admin' => $admin]);
    }

    private function makeShare(User $owner, array $attrs = [], int $bytes = 0): Share
    {
        $path = 'bulk-test/' . $owner->id . '/' . uniqid();

        if ($bytes > 0) {
            $folder = storage_path('app/shares/' . $path);
            File::ensureDirectoryExists($folder);
            file_put_contents($folder . '/file.bin', str_repeat('x', $bytes));
            $this->folders[] = storage_path('app/shares/bulk-test');
        }

        return Share::create(array_merge([
            'user_id' => $owner->id,
            'name' => 'Share ' . uniqid(),
            'description' => '',
            'path' => $path,
            'long_id' => 'share-' . uniqid(),
            'size' => $bytes,
            'file_count' => $bytes > 0 ? 1 : 0,
            'download_limit' => null,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(30),
            'status' => 'ready',
        ], $attrs));
    }

    public function test_only_admins_can_bulk_delete(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner);

        $this->postJson(self::URL, ['share_ids' => [$share->id], 'mode' => 'request'])
            ->assertStatus(401);

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson(self::URL, ['share_ids' => [$share->id], 'mode' => 'request']);
        $this->assertContains($response->status(), [401, 403]);

        $this->assertSame('ready', $share->fresh()->status);
    }

    public function test_request_mode_puts_shares_into_pending_deletion(): void
    {
        $admin = $this->makeUser(true);
        $owner = $this->makeUser();
        $active = $this->makeShare($owner);
        $expired = $this->makeShare($owner, ['expires_at' => Carbon::now()->subDay()]);
        $pending = $this->makeShare($owner, ['status' => 'pending_deletion']);
        $deleted = $this->makeShare($owner, ['status' => 'deleted']);

        $response = $this->actingAs($admin, 'sanctum')->postJson(self::URL, [
            'share_ids' => [$active->id, $expired->id, $pending->id, $deleted->id, 999999],
            'mode' => 'request',
        ])->assertOk();

        $this->assertEqualsCanonicalizing([$active->id, $expired->id], $response->json('data.requested'));
        $this->assertEqualsCanonicalizing([$pending->id, $deleted->id], $response->json('data.skipped'));
        $this->assertSame([999999], $response->json('data.not_found'));
        $this->assertSame(0, $response->json('data.freed_bytes'));

        foreach ([$active, $expired] as $share) {
            $fresh = $share->fresh();
            $this->assertSame('pending_deletion', $fresh->status);
            $this->assertSame('admin', $fresh->deletion_requested_by);
            $this->assertNotNull($fresh->deletion_requested_at);
        }
        $this->assertSame('deleted', $deleted->fresh()->status);
    }

    public function test_requested_shares_can_still_be_restored(): void
    {
        $admin = $this->makeUser(true);
        $share = $this->makeShare($this->makeUser());

        $this->actingAs($admin, 'sanctum')
            ->postJson(self::URL, ['share_ids' => [$share->id], 'mode' => 'request'])
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/shares/{$share->id}/undo-deletion")
            ->assertOk();

        $this->assertSame('ready', $share->fresh()->status);
    }

    public function test_immediate_mode_needs_the_typed_confirmation(): void
    {
        $admin = $this->makeUser(true);
        $share = $this->makeShare($this->makeUser(), [], 1024);

        foreach ([null, '', 'delete', 'yes'] as $confirmation) {
            $payload = ['share_ids' => [$share->id], 'mode' => 'immediate'];
            if ($confirmation !== null) {
                $payload['confirmation'] = $confirmation;
            }
            $this->actingAs($admin, 'sanctum')->postJson(self::URL, $payload)->assertStatus(422);
        }

        $this->assertSame('ready', $share->fresh()->status);
        $this->assertDirectoryExists(storage_path('app/shares/' . $share->path));
    }

    public function test_immediate_mode_removes_the_files_and_reports_freed_space(): void
    {
        $admin = $this->makeUser(true);
        $owner = $this->makeUser();
        $big = $this->makeShare($owner, [], 4096);
        $pending = $this->makeShare($owner, ['status' => 'pending_deletion'], 1024);
        $alreadyDeleted = $this->makeShare($owner, ['status' => 'deleted']);

        $response = $this->actingAs($admin, 'sanctum')->postJson(self::URL, [
            'share_ids' => [$big->id, $pending->id, $alreadyDeleted->id],
            'mode' => 'immediate',
            'confirmation' => 'DELETE',
        ])->assertOk();

        $this->assertEqualsCanonicalizing([$big->id, $pending->id], $response->json('data.deleted'));
        $this->assertSame([$alreadyDeleted->id], $response->json('data.skipped'));
        $this->assertSame(5120, $response->json('data.freed_bytes'));

        foreach ([$big, $pending] as $share) {
            $this->assertSame('deleted', $share->fresh()->status);
            $this->assertDirectoryDoesNotExist(storage_path('app/shares/' . $share->path));
        }

        // An active share went through pending deletion first, as a single
        // deletion would, so it is clear an admin removed it
        $this->assertSame('admin', $big->fresh()->deletion_requested_by);
    }

    public function test_invalid_requests_are_refused(): void
    {
        $admin = $this->makeUser(true);
        $share = $this->makeShare($this->makeUser());

        $this->actingAs($admin, 'sanctum')->postJson(self::URL, ['share_ids' => [], 'mode' => 'request'])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson(self::URL, ['share_ids' => [$share->id], 'mode' => 'wipe'])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson(self::URL, ['share_ids' => range(1, 501), 'mode' => 'request'])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson(self::URL, ['share_ids' => ['abc'], 'mode' => 'request'])->assertStatus(422);

        $this->assertSame('ready', $share->fresh()->status);
    }
}
