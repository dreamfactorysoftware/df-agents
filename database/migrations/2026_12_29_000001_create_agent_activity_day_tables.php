<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The calls of the request log counted per day, and up to which entry they are counted. Filled by agents:count-days
 * and by nothing else: the log stays the record, and a count that is lost can be made again from it.
 *
 * `cell` is a digest of the day, the caller, the API and the table. An index over all of these columns would be longer
 * than some databases allow, and a column that can be null does not count as the same in a unique index.
 */
return new class extends Migration {
    private const DAY = 'agent_activity_day';
    private const MARK = 'agent_activity_day_mark';

    public function up(): void
    {
        if (!Schema::hasTable(self::DAY)) {
            Schema::create(self::DAY, function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->string('cell', 64);
                $t->string('day', 10);
                $t->unsignedInteger('app_id')->nullable();
                $t->unsignedInteger('agent_id')->nullable();
                $t->unsignedInteger('user_id')->nullable();
                $t->unsignedInteger('role_id')->nullable();
                $t->string('service_name', 64);
                $t->string('table_name', 191)->nullable();
                foreach (['reads', 'creates', 'changes', 'deletes', 'refused', 'limited', 'failed'] as $number) {
                    $t->bigInteger($number)->default(0);
                }
                $t->dateTime('last_at')->nullable();
                $t->unique('cell', 'agent_activity_day_cell_unique');
                $t->index(['day', 'app_id'], 'agent_activity_day_day_app_index');
                $t->index(['service_name', 'table_name', 'day'], 'agent_activity_day_table_index');
            });
        }
        if (!Schema::hasTable(self::MARK)) {
            Schema::create(self::MARK, function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->string('name', 32);
                $t->bigInteger('last_id')->default(0);
                $t->string('first_day', 10)->nullable();
                $t->dateTime('updated_at')->nullable();
                $t->unique('name', 'agent_activity_day_mark_name_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(self::MARK);
        Schema::dropIfExists(self::DAY);
    }
};
