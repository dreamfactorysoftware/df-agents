<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Those of the covered fields of an answer that nothing came of. Null on calls
 * without covered fields, on those from before, and where data masking does
 * not say it.
 */
return new class extends Migration {
    private const TABLE = 'agent_activity_ledger';
    private const COLUMN = 'none_fields';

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
