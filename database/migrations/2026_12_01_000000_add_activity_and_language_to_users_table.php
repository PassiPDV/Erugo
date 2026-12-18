<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets admins see who is signed in right now and when each user was last
 * active (a timestamp only: no sign-in history and no IP addresses), and
 * remembers the language a user last used so mails sent to them outside a
 * request (expiry warnings, download notices) can use it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_activity_at')->nullable()->index();
            $table->timestamp('last_logout_at')->nullable();
            $table->string('language', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['last_activity_at']);
            $table->dropColumn(['last_activity_at', 'last_logout_at', 'language']);
            // Installs from an earlier build of this change also have this one
            if (Schema::hasColumn('users', 'session_version')) {
                $table->dropColumn('session_version');
            }
        });
    }
};
