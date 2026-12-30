<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The covered columns a filter or a link used in a call that found nothing.
 * Null on all other calls, on those from before, and where data masking does
 * not say it.
 */
return new class extends Migration {
    private const TABLE = 'agent_activity_ledger';
    private const COLUMN = 'no_rows';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE) && !Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->text(self::COLUMN)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn(self::COLUMN));
        }
    }
};
