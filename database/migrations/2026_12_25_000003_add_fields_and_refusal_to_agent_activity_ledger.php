<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a call answered with and what stood in its way: the names of the
 * personal data fields that went out masked or real, the service and table the
 * role did not cover (for a call with related records often not the one in the
 * path), and the start in milliseconds, which tells apart the MCP tool calls
 * that share a trace id. Rows from before have none of them.
 *
 * One statement for MySQL and MariaDB, and up() can be run again: see the
 * migration that added the outcome.
 */
return new class extends Migration {
    private const TABLE = 'agent_activity_ledger';

    private const COLUMNS = ['masked_fields', 'real_fields', 'personal', 'refused_service', 'refused_table', 'started_ms'];

    private const INDEXES = [
        'agent_activity_ledger_personal_id_index' => ['personal', 'id'],
        // Holds all that system/request_log?view=addresses reads.
        'agent_activity_ledger_app_address_index' => ['app_id', 'client_ip', 'occurred_at', 'outcome', 'console'],
    ];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
        $columns = array_filter(self::COLUMNS, fn (string $name) => !Schema::hasColumn(self::TABLE, $name));
        $indexes = array_filter(self::INDEXES, fn (array $on) => !Schema::hasIndex(self::TABLE, $on));
        if (!$columns && !$indexes) {
            return;
        }

        $this->alter(function (Blueprint $table) use ($columns, $indexes): void {
            foreach ($columns as $name) {
                match ($name) {
                    'masked_fields', 'real_fields' => $table->text($name)->nullable(),
                    'personal'                     => $table->unsignedTinyInteger($name)->nullable(),
                    'refused_service'              => $table->string($name, 128)->nullable(),
                    'refused_table'                => $table->string($name, 256)->nullable(),
                    'started_ms'                   => $table->unsignedBigInteger($name)->nullable(),
                };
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
            self::COLUMNS,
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
