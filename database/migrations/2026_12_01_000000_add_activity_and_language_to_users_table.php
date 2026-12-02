<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets admins see who is signed in right now and when each user was last
 * active, and remembers the language a user last used so mails sent to them
 * outside a request (expiry warnings, download notices) can use it. Admins
 * can also sign a user out everywhere (session_version).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_activity_at')->nullable()->index();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->timestamp('last_logout_at')->nullable();
            $table->string('language', 10)->nullable();
            // Raised when an admin signs the user out everywhere; tokens carry
            // the version they were issued with (claim "sv")
            $table->unsignedInteger('session_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['last_activity_at']);
            $table->dropColumn(['last_activity_at', 'last_login_at', 'last_login_ip', 'last_logout_at', 'language', 'session_version']);
        });
    }
};
