<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The key an environment had before its last rotation, accepted until its grace
 * window ends so running SDKs can be redeployed with the new key without a gap.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table) {
            $table->string('previous_sdk_key', 64)->nullable()->index();
            $table->timestamp('previous_sdk_key_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table) {
            $table->dropIndex(['previous_sdk_key']);
            $table->dropColumn(['previous_sdk_key', 'previous_sdk_key_expires_at']);
        });
    }
};
