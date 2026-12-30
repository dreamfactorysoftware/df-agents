<?php

namespace DreamFactory\Core\Agents\Support;

use Carbon\Carbon;
use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Since when this server records calls, refusals and the columns that were answered: the one answer to that, for the
 * request log, the pages about keys and calls, Data Masking and its evidence report (df-masking asks for it by name).
 *
 * null: that is not recorded, or there is no call yet. Where the server began to record something and no call came since,
 * it is known from now on.
 */
final class RecordedSince
{
    private const FORMAT = 'Y-m-d H:i:s';

    private function __construct()
    {
    }

    /** @return array{calls: ?string, refused: ?string, columns: ?string} times in UTC */
    public static function all(): array
    {
        if (!Schema::hasTable(ActivityLedger::TABLE)) {
            return ['calls' => null, 'refused' => null, 'columns' => null];
        }
        $calls = self::calls();

        return [
            'calls'   => $calls,
            'refused' => $calls === null ? null : self::refused($calls),
            'columns' => self::utc(Reads::notedSince()),
        ];
    }

    /** The time of the oldest call that is kept. */
    public static function calls(): ?string
    {
        return self::firstAfter(0);
    }

    /** Entries without an outcome are of a time when calls that never reached a service were not written. */
    private static function refused(string $calls): ?string
    {
        if (!Schema::hasColumn(ActivityLedger::TABLE, 'outcome')) {
            return null;
        }
        $old = DB::table(ActivityLedger::TABLE)->whereNull('outcome')->max('id');

        return $old === null ? $calls : self::firstAfter((int) $old) ?? self::utc(Carbon::now());
    }

    private static function firstAfter(int $id): ?string
    {
        return self::utc(DB::table(ActivityLedger::TABLE)->where('id', '>', $id)->orderBy('id')->value('occurred_at'));
    }

    private static function utc($value): ?string
    {
        return empty($value) ? null : Carbon::parse($value)->utc()->format(self::FORMAT);
    }
}
