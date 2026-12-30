<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use DreamFactory\Core\System\Components\ServerPlace;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The calls of the request log per day, caller, API and table. A day is one at the place of the server (ServerPlace).
 *
 * Entries are counted in the order of their ids, up to a mark, and the mark moves in the same transaction as the
 * numbers: it moves only from where the counting began, so of two counters at the same time one adds nothing.
 * What is not counted yet is read from the log itself (after()), by the same query, so a report misses nothing.
 */
final class DayCount
{
    public const TABLE = 'agent_activity_day';
    public const MARK = 'agent_activity_day_mark';
    private const NAME = 'ledger';

    /** Days one can ask about, and what is counted when the counting begins. */
    public const MAX_DAYS = 31;

    /** Column => what it holds of the calls that were answered. */
    private const VERBS = [
        'creates' => "verb = 'POST'",
        'changes' => "verb in ('PUT', 'PATCH')",
        'deletes' => "verb = 'DELETE'",
        'reads'   => "verb not in ('POST', 'PUT', 'PATCH', 'DELETE')",
    ];
    public const NUMBERS = ['reads', 'creates', 'changes', 'deletes', 'refused', 'limited', 'failed'];
    public const CELL = ['app_id', 'agent_id', 'user_id', 'role_id', 'service_name', 'table_name'];

    /** Entries counted in one transaction. */
    private const BATCH = 10000;

    /** Seconds after which an entry with a lower id is there as well: two calls can write theirs in the other order. */
    private const SETTLED = 60;

    private const MAX_SERVICE = 64;
    private const MAX_TABLE = 191;

    public static function available(): bool
    {
        return class_exists(ServerPlace::class) && Schema::hasTable(self::TABLE) && Schema::hasTable(self::MARK) && RequestLogReport::available();
    }

    /**
     * Counts what is waiting.
     *
     * @param int $seconds after which it stops and leaves the rest to the next run
     * @return int by how much the mark has moved; numbers of entries can have gaps
     */
    public static function run(int $seconds = 240, int $batch = self::BATCH): int
    {
        $end = microtime(true) + $seconds;
        $before = $last = self::begin()->last_id;
        $to = self::settled($last);
        while ($last < $to && microtime(true) < $end) {
            $next = min($last + $batch, $to);
            if (!self::add($last, $next)) {
                break; // another server is counting
            }
            $last = $next;
        }
        self::prune();

        return $last - $before;
    }

    /** Where the counting is, also before it ever began. */
    public static function mark(): object
    {
        $mark = DB::table(self::MARK)->where('name', self::NAME)->first(['last_id', 'first_day']);
        if ($mark !== null) {
            return (object) ['last_id' => (int) $mark->last_id, 'first_day' => $mark->first_day];
        }
        // Nobody can ask about older days.
        $day = ServerPlace::day(-self::MAX_DAYS);
        $first = DB::table(ActivityLedger::TABLE)->where('occurred_at', '>=', RequestLogReport::stored(ServerPlace::startOf($day)))->min('id');
        if ($first === null) {
            return (object) ['last_id' => (int) DB::table(ActivityLedger::TABLE)->max('id'), 'first_day' => ServerPlace::day()];
        }
        $older = DB::table(ActivityLedger::TABLE)->where('id', '<', $first)->exists();

        return (object) [
            'last_id'   => (int) $first - 1,
            'first_day' => $older ? $day : self::dayOf(DB::table(ActivityLedger::TABLE)->where('id', $first)->value('occurred_at')),
        ];
    }

    /** The first day the numbers are about; older ones go when the calls themselves go. */
    public static function since(object $mark): string
    {
        $keep = self::keptFrom();

        return $keep === null ? $mark->first_day : max($mark->first_day, $keep);
    }

    /**
     * The entries after an id by day and cell, those of tests and pages of the admin interface left out.
     *
     * @return Collection<int, object> with day, the columns of CELL, NUMBERS and last_at (UTC)
     */
    public static function after(int $id, string $from, string $to, ?\Closure $only = null): Collection
    {
        return self::groups(static function (Builder $query) use ($id, $only): void {
            $query->where('id', '>', $id);
            $only && $only($query);
        }, $from, $to);
    }

    /** A column in an expression: `reads` is a word of its own on MySQL. */
    public static function quoted(string $column): string
    {
        return DB::connection()->getQueryGrammar()->wrap($column);
    }

    /** A name as the count keeps it. */
    public static function service(string $name): string
    {
        return mb_substr($name, 0, self::MAX_SERVICE);
    }

    public static function table(?string $name): ?string
    {
        return $name === null ? null : mb_substr($name, 0, self::MAX_TABLE);
    }

    private static function begin(): object
    {
        $mark = self::mark();
        try {
            if (!DB::table(self::MARK)->where('name', self::NAME)->exists()) {
                DB::table(self::MARK)->insert(['name' => self::NAME, 'updated_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')] + (array) $mark);
            }
        } catch (UniqueConstraintViolationException) {
            return self::mark(); // another server began just now
        }

        return $mark;
    }

    /** The last entry up to which all have been written; 0 when nothing is waiting. */
    private static function settled(int $last): int
    {
        $ledger = DB::table(ActivityLedger::TABLE)->where('id', '>', $last);
        // First the highest: an entry that comes between the two questions is above it.
        $highest = (clone $ledger)->max('id');
        // An entry from far in the future has its time from a clock that was wrong, and would hold up the count for as long.
        $young = (clone $ledger)->where('occurred_at', '>', RequestLogReport::stored(now()->subSeconds(self::SETTLED)))
            ->where('occurred_at', '<', RequestLogReport::stored(now()->addDay()))->min('id');

        // Not simply the id before the young one: when that is missing, its entry may be on its way.
        return (int) ($young === null ? $highest : $ledger->where('id', '<', min($highest + 1, $young))->max('id'));
    }

    /** Adds the entries of a range of ids and moves the mark. False when somebody else did it. */
    private static function add(int $last, int $next): bool
    {
        // Read before the transaction, which other writers may have to wait for. These entries do not change any more.
        $groups = self::groups(
            static fn (Builder $query) => $query->where('id', '>', $last)->where('id', '<=', $next),
            ServerPlace::day(-self::MAX_DAYS),
            ServerPlace::day()
        );

        return DB::transaction(static function () use ($groups, $last, $next): bool {
            $moved = DB::table(self::MARK)->where('name', self::NAME)->where('last_id', $last)
                ->update(['last_id' => $next, 'updated_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')]);
            if ($moved !== 1) {
                return false;
            }
            self::write($groups);

            return true;
        });
    }

    private static function write(Collection $groups): void
    {
        $cells = [];
        foreach ($groups as $group) {
            $row = ['day' => $group->day];
            foreach (self::CELL as $column) {
                $row[$column] = $group->$column;
            }
            $cell = hash('sha256', json_encode(array_map(static fn ($value) => $value === null ? null : (string) $value, array_values($row)), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            // Long names can be the same once they are cut.
            $cells[$cell] ??= ['cell' => $cell] + $row + array_fill_keys(self::NUMBERS, 0) + ['last_at' => null];
            foreach (self::NUMBERS as $number) {
                $cells[$cell][$number] += $group->$number;
            }
            $cells[$cell]['last_at'] = max($cells[$cell]['last_at'], $group->last_at);
        }
        // SQL Server takes at most 2100 parameters in a statement.
        foreach (array_chunk($cells, 100, true) as $chunk) {
            $there = DB::table(self::TABLE)->whereIn('cell', array_keys($chunk))->pluck('last_at', 'cell');
            foreach ($there as $cell => $lastAt) {
                $add = array_filter(array_intersect_key($chunk[$cell], array_flip(self::NUMBERS)));
                DB::table(self::TABLE)->where('cell', $cell)->incrementEach($add, ['last_at' => max(self::utcOf($lastAt), $chunk[$cell]['last_at'])]);
            }
            if ($new = array_diff_key($chunk, $there->all())) {
                DB::table(self::TABLE)->insert(array_values($new));
            }
        }
    }

    /** @param \Closure(Builder): mixed $only which entries */
    private static function groups(\Closure $only, string $from, string $to): Collection
    {
        // Few entries come after the mark, and many are of these days: written this way no database takes the index on the time.
        $ledger = DB::table(ActivityLedger::TABLE)
            ->whereRaw('coalesce(occurred_at, occurred_at) >= ?', [RequestLogReport::stored(ServerPlace::startOf($from))])
            ->whereRaw('coalesce(occurred_at, occurred_at) <= ?', [RequestLogReport::stored(ServerPlace::endOf($to))]);
        $only($ledger);
        RequestLogReport::withoutConsole($ledger);
        if ($old = array_keys(GivenAgain::oldKeysOfOthers())) {
            // Refused for an old key of a deleted app whose number another one has now.
            $ledger->whereRaw("not (coalesce(reason, '') = '" . Refusal::OLD_KEY . "' and coalesce(app_id, 0) in (" . implode(',', $old) . '))');
        }
        $ends = (clone $ledger)->selectRaw('min(occurred_at) as first_at, max(occurred_at) as last_at')->first();
        if (empty($ends->first_at)) {
            return collect();
        }
        [$sql, $bindings] = self::daySql(self::dayOf($ends->first_at), self::dayOf($ends->last_at));
        $ledger->select(['app_id', 'agent_id', 'role_id', 'service_name', 'table_name', 'verb', 'outcome', 'status_code', 'occurred_at'])
            ->selectRaw(RequestLogReport::personSql() . ' as user_id')->selectRaw("$sql as day", $bindings);

        // In a subquery: with parameters of its own in the grouping, the day would be another expression than in the list.
        $by = ['day', ...self::CELL];
        $query = DB::query()->fromSub($ledger, 'l')->select($by)->groupBy($by)->selectRaw('max(occurred_at) as last_at, count(*) as calls');
        foreach (self::VERBS as $name => $verb) {
            $query->selectRaw('sum(case when ' . CallOutcome::sql(CallOutcome::OK) . " and $verb then 1 else 0 end) as " . self::quoted($name));
        }
        foreach ([CallOutcome::REFUSED, CallOutcome::LIMITED] as $outcome) {
            $query->selectRaw('sum(case when ' . CallOutcome::sql($outcome) . " then 1 else 0 end) as " . self::quoted($outcome));
        }

        return $query->get()->each(static function (object $group): void {
            $group->failed = (int) $group->calls;
            foreach (array_diff(self::NUMBERS, ['failed']) as $number) {
                $group->$number = (int) $group->$number;
                $group->failed -= $group->$number; // what is none of them has failed
            }
            $group->service_name = self::service((string) $group->service_name);
            $group->table_name = self::table($group->table_name);
            $group->last_at = Carbon::parse($group->last_at)->utc()->format('Y-m-d H:i:s');
            unset($group->calls);
        });
    }

    /** @return array{0: string, 1: string[]} the day of an entry between two days, both included */
    private static function daySql(string $first, string $last): array
    {
        $sql = '';
        $bindings = [];
        for ($day = $first; $day < $last; $day = $next) {
            $next = Carbon::parse($day, 'UTC')->addDay()->format('Y-m-d');
            $sql .= ' when occurred_at < ? then ' . "'$day'";
            $bindings[] = RequestLogReport::stored(ServerPlace::startOf($next));
        }

        return [$sql === '' ? "'$last'" : "case$sql else '$last' end", $bindings];
    }

    /** The day at the place of the server of a time as the log keeps it. */
    public static function dayOf(mixed $at): string
    {
        return Carbon::parse($at)->setTimezone(ServerPlace::timezone())->format('Y-m-d');
    }

    private static function utcOf(mixed $lastAt): ?string
    {
        return $lastAt === null ? null : Carbon::parse($lastAt, 'UTC')->format('Y-m-d H:i:s');
    }

    /** The numbers are kept as long as the calls they are of. */
    private static function keptFrom(): ?string
    {
        $days = (int) config('df-agents.ledger.retention_days', 90);

        return $days > 0 ? ServerPlace::day(-$days) : null;
    }

    private static function prune(): void
    {
        if (($from = self::keptFrom()) !== null) {
            DB::table(self::TABLE)->where('day', '<', $from)->delete();
        }
    }
}
