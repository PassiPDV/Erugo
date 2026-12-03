<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lockouts after too many wrong share passwords (App\Support\SharePasswordGuard),
 * so admins can see who is locked out and lift a lockout.
 *
 * A row only exists while a lockout runs. It holds no IP address: a visitor
 * lockout keeps a keyed hash of the address (it can't be turned back into
 * the address), just so the lockout hits the right visitor.
 *
 * Also adds the admin settings for how many wrong tries are allowed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('share_password_lockouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('share_id')->constrained()->cascadeOnDelete();
            // "visitor": one visitor; "share": every visitor of this share
            $table->string('scope', 10);
            $table->string('client_hash', 64)->nullable();
            $table->unsignedInteger('failed_attempts');
            $table->timestamp('locked_until');
            $table->timestamps();

            $table->index(['share_id', 'locked_until']);
        });

        $now = now();
        $settings = [
            // wrong tries a visitor may make on one share ...
            'share_password_max_attempts' => '10',
            // ... before being locked out for this many minutes (wrong tries
            // are counted within the same time)
            'share_password_lockout_minutes' => '1',
            // wrong tries by all visitors of one share together (0 = off) ...
            'share_password_max_attempts_total' => '100',
            // ... within this many minutes, then the share is locked for
            // everyone for that time
            'share_password_total_window_minutes' => '10',
        ];
        foreach ($settings as $key => $value) {
            DB::table('settings')->insertOrIgnore([
                'key' => $key,
                'value' => $value,
                'previous_value' => null,
                'group' => 'system.shares',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('share_password_lockouts');
        DB::table('settings')->whereIn('key', [
            'share_password_max_attempts',
            'share_password_lockout_minutes',
            'share_password_max_attempts_total',
            'share_password_total_window_minutes',
        ])->delete();
    }
};
