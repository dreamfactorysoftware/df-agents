<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * True on calls that came with the key of the admin interface and were not
 * made by an administrator: real calls. Null on all others, and on those from
 * before, which keep the kind they had.
 */
return new class extends Migration {
    private const TABLE = 'agent_activity_ledger';
    private const COLUMN = 'not_interface';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE) && !Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->boolean(self::COLUMN)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn(self::COLUMN));
        }
    }
};
