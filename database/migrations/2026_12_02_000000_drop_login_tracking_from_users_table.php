<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An earlier build of this change also stored when and from which IP address
 * each user last signed in. That is no longer recorded: this removes the two
 * columns and everything already stored in them. Installs that never had
 * them are left as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['last_login_ip', 'last_login_at'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }

    public function down(): void
    {
        // Deliberately not restored: the data is gone and should stay gone.
    }
};
