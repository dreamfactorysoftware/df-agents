<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whose an entry of the ledger is when its number was given again: some
 * databases give the number of a deleted record to the next new one. An entry
 * older than the key is of the deleted one, and so is a refused call with a key
 * that was deleted before the new one was made.
 */
final class GivenAgain
{
    /** Table => the column of the ledger with its numbers. */
    private const COLUMNS = ['app' => 'app_id', 'user' => 'user_id'];

    /** Whether an entry of that time is about the record with its number now. */
    public static function isOf(?object $record, $at): bool
    {
        return $record !== null
            && (empty($record->created_date) || empty($at) || strtotime($at) >= strtotime($record->created_date));
    }

    /**
     * Keys of which only a deleted one with the same number was ever replaced or
     * deleted: a call with an old key is of that one.
     *
     * @return array<int, true> by app id
     */
    public static function oldKeysOfOthers(): array
    {
        if (!Schema::hasTable(OldKeys::TABLE)) {
            return [];
        }
        $ids = DB::table(OldKeys::TABLE . ' as o')->join('app as a', 'a.id', '=', 'o.app_id')
            ->groupBy('o.app_id', 'a.created_date')->havingRaw('max(o.retired_at) < a.created_date')->pluck('o.app_id');

        return array_fill_keys($ids->map(fn ($id) => (int) $id)->all(), true);
    }

    /**
     * Only the calls of the one that has a number now. When the time asked for
     * ends before that one was made, the calls of those before.
     */
    public static function only(Builder $query, string $table, int $id, string $date, ?Carbon $until, ?string $reason = null): void
    {
        $made = DB::table($table)->where('id', $id)->value('created_date');
        if (empty($made) || $until?->lt(Carbon::parse($made))) {
            return;
        }
        $query->where($date, '>=', $made);
        if ($reason !== null && isset(self::oldKeysOfOthers()[$id])) {
            $query->whereRaw("coalesce($reason, '') <> ?", [Refusal::OLD_KEY]);
        }
    }

    /**
     * The condition for the entries of those before, for the numbers in some
     * groups of entries; null when there are none.
     *
     * @param iterable<object> $groups with first_any, the time of their oldest entry
     * @param string $id where a group has the number
     * @param string|null $sql what the groups have there, when it is not the column itself
     */
    public static function before(string $table, iterable $groups, string $id, ?string $sql = null): ?string
    {
        $first = [];
        foreach ($groups as $group) {
            $number = (int) $group->$id;
            if ($number !== 0) {
                $first[$number] = min($first[$number] ?? $group->first_any, $group->first_any);
            }
        }
        $column = self::COLUMNS[$table];
        $old = $table === 'app' ? array_intersect_key(self::oldKeysOfOthers(), $first) : [];
        $conditions = [];
        foreach (array_chunk(array_keys($first), 1000) as $chunk) {
            foreach (DB::table($table)->whereIn('id', $chunk)->get(['id', 'created_date']) as $record) {
                $number = (int) $record->id;
                $is = isset($old[$number]) ? "reason = '" . Refusal::OLD_KEY . "'" : '';
                if (!self::isOf($record, $first[$number])) {
                    // By number and not by time: every database groups by whole numbers in the same way.
                    $own = DB::table(ActivityLedger::TABLE)->where($column, $number)
                        ->where('occurred_at', '>=', $record->created_date)->min('id');
                    $is = $own === null ? '1 = 1' : 'id < ' . (int) $own . ($is === '' ? '' : " or $is");
                }
                if ($is !== '') {
                    $conditions[] = '(' . ($sql ?? $column) . " = $number and ($is))";
                }
            }
        }

        return $conditions ? 'case when ' . implode(' or ', $conditions) . ' then 1 else 0 end' : null;
    }
}
