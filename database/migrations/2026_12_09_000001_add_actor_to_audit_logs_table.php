<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Changes made from the command line (environment creation, SDK key rotation) have no
 * signed-in operator, so user_id becomes nullable and every row names its actor: `user`
 * for the dashboard, where user_id is always set, and `cli` for artisan commands.
 * Existing rows were all written by operators and take the `user` default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->string('actor', 20)->default('user');
        });
    }

    public function down(): void
    {
        // Audit rows are never deleted, and command line rows have no user to restore.
        if (DB::table('audit_logs')->whereNull('user_id')->exists()) {
            throw new RuntimeException('audit_logs holds command line rows without a user; user_id cannot be made required again.');
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropColumn('actor');
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};
