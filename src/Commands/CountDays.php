<?php

declare(strict_types=1);

namespace DreamFactory\Core\Agents\Commands;

use DreamFactory\Core\Agents\Support\DayCount;
use Illuminate\Console\Command;

/**
 * Adds the calls of the request log to the count per day, so that a week can be told without reading every call.
 * Scheduled every five minutes while available().
 */
class CountDays extends Command
{
    protected $signature = 'agents:count-days';

    protected $description = 'Count the calls of the request log per day, caller and table';

    /** Whether the count and its tables are there. */
    public static function available(): bool
    {
        return DayCount::available();
    }

    public function handle(): int
    {
        if (!self::available()) {
            $this->info('Nothing to do.');

            return self::SUCCESS;
        }
        DayCount::run();
        $this->info('The request log is counted up to entry ' . DayCount::mark()->last_id . '.');

        return self::SUCCESS;
    }
}
