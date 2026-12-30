<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ledger also takes calls that are refused, limited or fail, with the
 * reason, the shape of the query, the caller's name and whether the call came
 * from the admin interface, so system/request_log can show and filter them.
 * Every column is nullable: rows from before have no outcome, and it is read
 * from their status code.
 *
 * Laravel writes one ALTER TABLE per column and index. MySQL and MariaDB may
 * copy the table for each of them, so there they are joined into one statement;
 * the ledger takes a row per API request and can be the largest system table.
 *
 * up() skips what is already there, so it can be run again after it was
 * interrupted; down() only drops the names created here.
 */
return new class extends Migration {
    private const TABLE = 'agent_activity_ledger';

    /** column => length of the text, null for a boolean */
    private const COLUMNS = [
        'outcome'     => 16,
        'reason'      => 32,
        'error'       => 300,
        'query_shape' => 300,
        'client_ip'   => 45,
        'caller'      => 80,
        'console'     => null,
    ];

    /** One outcome, one key, one table or the admin interface's calls, each newest first. */
    private const INDEXES = [
        'agent_activity_ledger_outcome_id_index'    => ['outcome', 'id'],
        'agent_activity_ledger_app_id_id_index'     => ['app_id', 'id'],
        'agent_activity_ledger_service_table_index' => ['service_name', 'table_name', 'id'],
        'agent_activity_ledger_console_id_index'    => ['console', 'id'],
    ];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $columns = array_filter(
            self::COLUMNS,
            fn (string $name) => !Schema::hasColumn(self::TABLE, $name),
            ARRAY_FILTER_USE_KEY
        );
        $indexes = array_filter(self::INDEXES, fn (array $on) => !Schema::hasIndex(self::TABLE, $on));
        if (!$columns && !$indexes) {
            return;
        }

        $this->alter(function (Blueprint $table) use ($columns, $indexes): void {
            foreach ($columns as $name => $length) {
                ($length === null ? $table->boolean($name) : $table->string($name, $length))->nullable();
            }
            foreach ($indexes as $name => $on) {
                $table->index($on, $name);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        // SQL Server and SQLite refuse to drop a column that an index still uses.
        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasIndex(self::TABLE, $name)) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
        $columns = array_values(array_filter(
            array_keys(self::COLUMNS),
            fn (string $name) => Schema::hasColumn(self::TABLE, $name)
        ));
        if ($columns) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }

    private function alter(\Closure $change): void
    {
        $connection = Schema::getConnection();
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $statements = array_column($connection->pretend(fn () => Schema::table(self::TABLE, $change)), 'query');
            $prefix = 'alter table ' . $connection->getSchemaGrammar()->wrapTable(self::TABLE) . ' ';
            $parts = [];
            foreach ($statements as $statement) {
                if (stripos($statement, $prefix) !== 0) {
                    $parts = [];
                    break;
                }
                $parts[] = substr($statement, strlen($prefix));
            }
            if ($parts) {
                $connection->statement($prefix . implode(', ', $parts));

                return;
            }
        }

        Schema::table(self::TABLE, $change);
    }
};
