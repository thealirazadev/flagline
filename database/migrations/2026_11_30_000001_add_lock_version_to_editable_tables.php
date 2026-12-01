<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An edit counter on every row the dashboard edits through a full form, so a save
 * made from a page rendered before someone else's save is refused instead of
 * silently overwriting it (docs/decisions.md, section 13).
 */
return new class extends Migration
{
    private const TABLES = ['flags', 'flag_environments', 'rules'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedInteger('lock_version')->default(0);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('lock_version');
            });
        }
    }
};
