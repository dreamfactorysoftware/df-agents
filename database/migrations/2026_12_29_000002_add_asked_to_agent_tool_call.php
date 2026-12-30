<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an MCP tool was asked for, as the ledger keeps it for a data call: the
 * names in its options, with every value of a filter as "?". Null on calls from
 * before.
 */
return new class extends Migration {
    private const TABLE = 'agent_tool_call';
    private const COLUMN = 'asked';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE) && !Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->string(self::COLUMN, 300)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn(self::COLUMN));
        }
    }
};
