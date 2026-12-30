<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use DreamFactory\Core\System\Components\ServerPlace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * system/request_log?view=week: how often each caller used each table in the last days, from the count per day
 * (DayCount) and, for what is not counted yet, from the log.
 *
 * Callers have the names of system/rule_sheet: key:12, agent:5, chat:12, person:9:4, admins; nokey for calls without
 * a known key or person.
 */
final class WeekReport
{
    public const DEFAULT_DAYS = 7;
    public const DEFAULT_LIMIT = 5000;
    public const MAX_LIMIT = 20000;

    /** `by` => the fields of an entry. */
    private const FIELDS = [
        'caller'  => ['caller', 'role_id'],
        'service' => ['service'],
        'table'   => ['service', 'table'],
        'day'     => ['day'],
    ];

    /** Field => the columns it is made of. */
    private const COLUMNS = [
        'caller'  => ['app_id', 'agent_id', 'user_id'],
        'role_id' => ['role_id'],
        'service' => ['service_name'],
        'table'   => ['table_name'],
        'day'     => ['day'],
    ];

    /** Number of an entry => column of the count. */
    private const NUMBERS = [
        'read' => 'reads', 'create' => 'creates', 'change' => 'changes', 'delete' => 'deletes',
        'refused' => 'refused', 'limited' => 'limited', 'failed' => 'failed',
    ];

    /** Entries read from the log for one answer; with more waiting it is told from the count alone. */
    public const MAX_LIVE = 50000;

    private const TIME = 'Y-m-d\TH:i:s\Z';

    /** @return string[]|null the parts of `by`, null when one is unknown */
    public static function parts(string $by): ?array
    {
        $parts = array_values(array_unique(array_filter(array_map('trim', explode(',', strtolower($by))))));

        return $parts && !array_diff($parts, array_keys(self::FIELDS)) ? $parts : null;
    }

    /**
     * @param string[] $by parts of `by`
     * @param array $filters app_id (0: without a key), role_id, service, table
     */
    public static function of(int $days, array $by, array $filters, int $limit, int $offset, int $maxLive = self::MAX_LIVE): array
    {
        [$from, $to] = [ServerPlace::day(1 - $days), ServerPlace::day()];
        $fields = array_values(array_unique(array_merge(...array_map(static fn (string $part) => self::FIELDS[$part], $by))));
        $columns = array_merge(...array_map(static fn (string $field) => self::COLUMNS[$field], $fields));

        [$mark, $counted] = self::counted($from, $to, $columns, $filters);
        $waiting = DB::table(ActivityLedger::TABLE)->where('id', '>', $mark->last_id)->orderBy('id');
        $complete = (clone $waiting)->offset($maxLive)->limit(1)->value('id') === null;
        $liveFrom = $waiting->value('occurred_at');
        $live = $complete && $liveFrom !== null
            ? DayCount::after($mark->last_id, $from, $to, static fn (Builder $query) => self::filter($query, $filters, false))->all() : [];

        $entries = array_values(self::entries($counted, self::ofThoseNow($live, $from), $fields));

        return [
            config('df.resources_wrapper', 'resource') => array_slice($entries, $offset, $limit),
            'meta' => [
                'from'          => $from,
                'to'            => $to,
                'counted_since' => DayCount::since($mark),
                // false: some calls are still being counted and are in none of the numbers
                'complete'      => $complete,
                'live_from'     => ($liveFrom === null ? Carbon::now() : Carbon::parse($liveFrom))->utc()->format(self::TIME),
                'count'         => count($entries),
            ],
        ];
    }

    /** @return array{0: object, 1: iterable<object>} the mark and the numbers that go with it */
    private static function counted(string $from, string $to, array $columns, array $filters): array
    {
        $read = static function () use ($from, $to, $columns, $filters): iterable {
            $query = DB::table(DayCount::TABLE)->where('day', '>=', $from)->where('day', '<=', $to);
            self::filter($query, $filters, true);
            self::withoutThoseBefore($query, $from, $to);
            foreach (DayCount::NUMBERS as $number) {
                $column = DayCount::quoted($number);
                $query->selectRaw("sum($column) as $column");
            }

            return $query->addSelect($columns)->selectRaw('max(last_at) as last_at')->groupBy($columns)->get();
        };
        // The mark and the numbers change together, but not every database shows them together to two queries.
        for ($try = 0; $try < 2; $try++) {
            $mark = DayCount::mark();
            $counted = $read();
            if (DayCount::mark()->last_id === $mark->last_id) {
                return [$mark, $counted];
            }
        }

        return DB::transaction(static function () use ($read): array {
            DB::table(DayCount::MARK)->lockForUpdate()->get(['id']);

            return [DayCount::mark(), $read()];
        });
    }

    private static function filter(Builder $query, array $filters, bool $counted): void
    {
        foreach (['app_id' => 'app_id', 'role_id' => 'role_id', 'service' => 'service_name', 'table' => 'table_name'] as $name => $column) {
            if (!isset($filters[$name])) {
                continue;
            }
            $value = $filters[$name];
            if ($name === 'app_id' && $value === 0) {
                $query->whereNull($column);
                continue;
            }
            $query->where($column, match (true) {
                !$counted           => $value,
                $name === 'service' => DayCount::service($value),
                $name === 'table'   => DayCount::table($value),
                default             => $value,
            });
        }
    }

    /**
     * Without the days before a key or a person was made: a call from then is of a deleted one that had the same
     * number (GivenAgain).
     */
    private static function withoutThoseBefore(Builder $query, string $from, string $to): void
    {
        foreach (self::madeSince($from) as $column => $made) {
            foreach (array_chunk(array_keys($made), 500) as $ids) {
                $first = DB::table(DayCount::TABLE)->where('day', '>=', $from)->where('day', '<=', $to)
                    ->whereIn($column, $ids)->groupBy($column)->selectRaw("$column, min(day) as first_day")->pluck('first_day', $column);
                foreach ($first as $id => $day) {
                    if ($day < $made[$id]) {
                        $query->whereRaw("not (coalesce($column, 0) = ? and day < ?)", [(int) $id, $made[$id]]);
                    }
                }
            }
        }
    }

    /** The same for what was read from the log. */
    private static function ofThoseNow(iterable $live, string $from): iterable
    {
        $made = $live ? self::madeSince($from) : [];
        foreach ($live as $row) {
            if ($row->day >= ($made['app_id'][$row->app_id ?? 0] ?? '') && $row->day >= ($made['user_id'][$row->user_id ?? 0] ?? '')) {
                yield $row;
            }
        }
    }

    /** @return array<string, array<int, string>> column => id => the day it was made, for those made since a day */
    private static function madeSince(string $from): array
    {
        $since = RequestLogReport::stored(ServerPlace::startOf($from));
        $made = [];
        foreach (['app_id' => 'app', 'user_id' => 'user'] as $column => $table) {
            $made[$column] = DB::table($table)->where('created_date', '>=', $since)->pluck('created_date', 'id')
                ->map(static fn ($at) => DayCount::dayOf($at))->all();
        }

        return $made;
    }

    /** @param string[] $fields */
    private static function entries(iterable $counted, iterable $live, array $fields): array
    {
        $names = in_array('caller', $fields, true) ? self::names() : null;
        $entries = [];
        foreach ([$counted, $live] as $rows) {
            foreach ($rows as $row) {
                $entry = [];
                foreach ($fields as $field) {
                    $entry[$field] = match ($field) {
                        'caller'  => self::caller($row, $names),
                        'role_id' => $row->role_id === null ? null : (int) $row->role_id,
                        default   => $row->{self::COLUMNS[$field][0]},
                    };
                }
                $key = implode("\0", $entry);
                $entries[$key] ??= $entry + array_fill_keys(array_keys(self::NUMBERS), 0) + ['last_at' => null];
                foreach (self::NUMBERS as $name => $column) {
                    $entries[$key][$name] += (int) $row->$column;
                }
                $at = Carbon::parse($row->last_at, 'UTC')->format(self::TIME);
                $entries[$key]['last_at'] = max($entries[$key]['last_at'], $at);
            }
        }
        // By name and not by number: the pages of a long answer stay the same while calls come in.
        ksort($entries, SORT_STRING);

        return $entries;
    }

    private static function caller(object $row, array $names): string
    {
        return match (true) {
            $row->agent_id !== null => "agent:{$row->agent_id}",
            $row->app_id !== null && (int) $row->app_id !== $names['interface'] => (isset($names['chat'][(int) $row->app_id]) ? 'chat:' : 'key:') . $row->app_id,
            $row->user_id === null => 'nokey',
            isset($names['admins'][(int) $row->user_id]) => 'admins',
            default => "person:{$row->user_id}:" . (int) $row->role_id,
        };
    }

    /** @return array{interface: ?int, chat: array<int, int>, admins: array<int, int>} */
    private static function names(): array
    {
        $chat = DB::table('app')->where('name', 'like', 'ai-agent-app-role-%')->pluck('name', 'id')
            ->filter(static fn ($name) => preg_match('/^ai-agent-app-role-\d+$/D', $name) === 1)->keys()->all();

        return [
            'interface' => RequestLogReport::consoleAppId(),
            'chat'      => array_flip($chat),
            'admins'    => array_flip(RequestLogReport::administrators()),
        ];
    }
}
