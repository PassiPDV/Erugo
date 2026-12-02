<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * key => [default value, group]
     */
    private const SETTINGS = [
        'share_password_min_length' => ['10', 'system.shares'],
        'share_password_require_uppercase' => ['true', 'system.shares'],
        'share_password_require_lowercase' => ['true', 'system.shares'],
        'share_password_require_number' => ['true', 'system.shares'],
        'share_password_require_symbol' => ['false', 'system.shares'],
        'detect_browser_language' => ['true', 'system'],
    ];

    public function up(): void
    {
        foreach (self::SETTINGS as $key => [$value, $group]) {
            DB::table('settings')->insertOrIgnore([
                'key' => $key,
                'value' => $value,
                'previous_value' => null,
                'group' => $group,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
    }
};
