<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reads the activity ledger for system/request_log: single calls, MCP tool
 * calls with the data calls they made, totals per key and table, and the
 * addresses a key was used from.
 *
 * Pages go by id, newest first. Names are looked up once per page.
 */
class RequestLogReport
{
    private const LEDGER = ActivityLedger::TABLE;
    private const MCP_LOG = 'mcp_request_log';
    /** Path below an MCP server where the admin interface asks which tools it has. */
    private const TOOL_LIST = 'rpc';

    private const DATE_FORMAT = 'Y-m-d H:i:s';

    /** Entries of the summary. */
    public const MAX_SUMMARY = 2000;
    private const SUMMARY_DAYS = 30;

    /** Kinds of calls: not from the admin interface, tried or changed there, read by its pages. */
    public const REAL = 'real';
    public const TEST = 'test';
    public const READ = 'read';
    public const KINDS = [self::REAL, self::TEST, self::READ];

    /** Apps that come with DreamFactory. */
    private const BUILT_IN_APPS = [ActivityLedger::CONSOLE_APP, 'api_docs', 'file_manager'];

    /** @var int[]|null their ids, read once per answer */
    private static ?array $builtIn = null;

    /** Whether the ledger has that column, looked up once per answer. */
    private static ?bool $notInterface = null;

    /** Setting of the server for how many days a call is kept, 0 for as long as nobody deletes it. */
    public const RETENTION_SETTING = 'DF_AGENTS_LEDGER_RETENTION_DAYS';

    /** Most services view=failing looks at. */
    private const MAX_FAILING = 100;

    /** Kinds of refused calls that are listed with the counts. */
    public const MAX_REFUSALS = 100;

    /** Addresses on one page; there is only one. */
    public const MAX_ADDRESSES = 200;

    /** Rows read for 100 trace ids; a client may use one trace id for all it does. */
    private const MAX_TOOL_CALLS = 2000;

    /** Pages of tool calls that are looked through for one page with a certain outcome. */
    private const MAX_TOOL_STEPS = 10;

    /** Seconds between the log entries of a tool call and of its data calls, clocks of several servers included. */
    private const LOGGED_WITHIN = 300;

    /** Seconds; a tool call is logged when it ends, which can be long after its first data call. */
    private const LONGEST_TOOL_CALL = 3600;

    /** Rows without an outcome that are looked through for one page. */
    private const MAX_OLD_ROWS = 10000;

    /** The rows isSampled() is true for. */
    private const SAMPLED_SQL = "(outcome is not null and user_id is null and (app_id is null or reason = '"
        . Refusal::OLD_KEY . "'))";

    /** How the answer to a write without a record begins (df-core). */
    private const NO_RECORD = 'No record(s) detected in request';

    /** Parameter => ledger column, compared for equality. */
    private const COLUMNS = [
        'app_id'   => 'app_id',
        'user_id'  => 'user_id',
        'role_id'  => 'role_id',
        'agent_id' => 'agent_id',
        'service'  => 'service_name',
        'table'    => 'table_name',
        'verb'     => 'verb',
        'trace_id' => 'trace_id',
    ];

    /**
     * Single calls.
     *
     * @param array $filters checked values by parameter name (see Resources\RequestLog)
     */
    public static function calls(array $filters, int $limit): array
    {
        self::$builtIn = null;
        $filters = self::ofKind($filters);
        $consoleApp = self::consoleAppId();
        $lastOld = self::lastWithoutOutcome();
        [$rows, $next] = self::pageOfCalls($filters, $limit, $consoleApp, $lastOld);

        $administrators = self::administrators();
        $names = self::names($rows);
        $oldKeys = self::oldKeysOfOthers($rows);
        $tools = self::toolsBehind($rows);
        $calls = [];
        foreach ($rows as $row) {
            $outcome = self::outcome($row);
            $at = $row->occurred_at;
            $deleted = self::isOfDeletedKey($row, $at, $names['app'], $oldKeys);
            $console = (bool) $row->console || self::isOwnKey($row, $consoleApp);
            $lookup = self::isLookup($row, $consoleApp, $administrators);
            $calls[] = [
                'id'          => (int) $row->id,
                'at'          => self::utc($row->occurred_at),
                'trace_id'    => $row->trace_id,
                'built_in'    => !$deleted && self::isBuiltIn($row->app_id),
                'app_id'      => self::int($row->app_id),
                'key_deleted' => $deleted,
                'caller'      => $row->caller ?? ($deleted ? null : self::nameAt($names['app'], $row->app_id, $at)) ?? self::nameAt($names['user'], $row->user_id, $at),
                'user_id'     => self::int($row->user_id),
                'user'        => self::nameAt($names['user'], $row->user_id, $at),
                'agent_id'    => self::int($row->agent_id),
                'agent'       => $agent = self::nameAt($names['agent'], $row->agent_id, $at),
                // also the one that comes through an MCP server with the key of an app
                'by_agent'    => $agent ?? self::agentOfTool($tools[$row->id] ?? null),
                'role_id'     => self::int($row->role_id),
                'role'        => self::nameAt($names['role'], $row->role_id, $at),
                'service'     => $row->service_name,
                'resource'    => $row->resource,
                'table'       => $row->table_name,
                'verb'        => $row->verb,
                'status'      => (int) $row->status_code,
                'outcome'     => $outcome,
                'reason'      => $row->reason,
                'error'       => $row->error,
                // older rows of failed calls say 0
                'rows'        => $outcome === CallOutcome::OK ? self::int($row->row_count) : null,
                'duration_ms' => self::int($row->duration_ms),
                'query'       => $row->query_shape,
                'client_ip'   => $row->client_ip,
                'console'     => $console,
                'lookup'      => $lookup,
                'kind'        => $lookup ? self::READ : ($console ? self::TEST : self::REAL),
                'sampled'     => self::isSampled($row),
                'tool'        => isset($tools[$row->id]) ? array_diff_key($tools[$row->id], ['label' => 1]) : null,
                'by_tool'     => isset($tools[$row->id]) && !empty($row->by_tool),
                'write_check' => self::writeCheck($row),
            ] + self::fieldsAndRefusal($row);
        }

        return self::answer($calls, [
            'next_before'    => $next,
            'retention_days' => (int) config('df-agents.ledger.retention_days', 90),
            'retention_setting' => self::RETENTION_SETTING,
        ] + self::recorded() + (empty($filters['counts']) ? [] : self::counts($filters, $consoleApp) + ['totals' => self::totals($filters, $consoleApp, $administrators)]));
    }

    /**
     * How many calls the list has for each outcome, whichever of them is listed: the filters of the list
     * apply, but for the outcome, the admin interface (console) and the page (before). `tests`: how many of
     * them the admin interface made; the list has those as well, unless console=false leaves them out.
     * `sampled_calls`: how many of them may stand for more than one, all others are exact; `write_checks`:
     * how many only tried whether a write is allowed, by an answer that says so.
     *
     * `refusals`: the refused ones by who called what with which method and why, writes first, then the
     * most recent.
     *
     * @return array{counts: array<string, array{calls: int, tests: int, sampled: bool, sampled_calls: int, write_checks: int}>, refusals: list<array>, refusals_truncated: bool}
     */
    private static function counts(array $filters, ?int $consoleApp): array
    {
        $calls = function () use ($filters): Builder {
            $query = self::filtered(array_diff_key($filters, ['outcome' => 1, 'console' => 1, 'before' => 1]));
            // filtered() has done it for a single column and for calls that do not say what they answered
            return isset($filters['personal']) && !isset($filters['column']) && $filters['personal'] !== Reads::NOT_KNOWN && self::details()
                ? Reads::ofKind($query, $filters['personal']) : $query;
        };
        $test = self::consoleSql($consoleApp);
        $sum = "count(*) as calls, sum(case when $test then 1 else 0 end) as tests, max(case when " . self::SAMPLED_SQL . ' then 1 else 0 end) as sampled';
        $more = ', sum(case when ' . self::SAMPLED_SQL . ' then 1 else 0 end) as sampled_calls, sum(case when ' . self::writeCheckSql() . ' then 1 else 0 end) as write_checks';

        $none = ['calls' => 0, 'tests' => 0, 'sampled' => false, 'sampled_calls' => 0, 'write_checks' => 0];
        $counts = ['all' => $none] + array_fill_keys(CallOutcome::ALL, $none);
        // Rows without an outcome are told apart by their status; there are few different ones.
        foreach ($calls()->select(['outcome', 'status_code'])->selectRaw($sum . $more)->groupBy('outcome', 'status_code')->get() as $row) {
            foreach (['all', self::outcome($row)] as $kind) {
                $counts[$kind]['calls'] += (int) $row->calls;
                $counts[$kind]['tests'] += (int) $row->tests;
                $counts[$kind]['sampled_calls'] += (int) $row->sampled_calls;
                $counts[$kind]['write_checks'] += (int) $row->write_checks;
                $counts[$kind]['sampled'] = $counts[$kind]['sampled'] || (bool) $row->sampled;
            }
        }

        $found = collect();
        if ($counts[CallOutcome::REFUSED]['calls'] > 0) {
            $groups = ['app_id', 'user_id', 'role_id', 'service_name', 'table_name', 'verb', 'reason', ...array_intersect(self::details(), ['refused_service', 'refused_table'])];
            $write = "case when verb in ('POST', 'PUT', 'PATCH', 'DELETE') then 1 else 0 end";
            $found = self::divided(fn () => $calls()->whereRaw(CallOutcome::sql(CallOutcome::REFUSED))->select($groups)->selectRaw($sum)
                ->selectRaw("max(id) as last_id, max(occurred_at) as last_at, min(occurred_at) as first_any, $write as writes")
                ->groupBy($groups)->orderByRaw("$write desc")->orderByRaw('max(id) desc')
                ->limit(self::MAX_REFUSALS + 1), 'user_id');
        }
        $more = $found->count() > self::MAX_REFUSALS;
        $found = $found->take(self::MAX_REFUSALS);
        $names = self::names($found->map(fn (object $row) => (object) ((array) $row + ['agent_id' => null])));
        $oldKeys = self::oldKeysOfOthers($found);
        $lastNames = self::pluckIn(self::LEDGER, $found->pluck('last_id'), 'caller');
        $lastAgents = self::agentsBehind($found->pluck('last_id'));
        $refusals = [];
        foreach ($found as $row) {
            $deleted = self::isOfDeletedKey($row, $row->last_at, $names['app'], $oldKeys);
            $refusals[] = [
                'built_in'        => !$deleted && self::isBuiltIn($row->app_id),
                'app_id'          => self::int($row->app_id),
                'key_deleted'     => $deleted,
                'user_id'         => self::int($row->user_id),
                'caller'          => self::pick($lastNames, $row->last_id) ?? ($deleted ? null : self::nameAt($names['app'], $row->app_id, $row->last_at))
                    ?? self::nameAt($names['user'], $row->user_id, $row->last_at),
                // of the last of these calls; an app and an agent can have the same key
                'last_by_agent'   => self::pick($lastAgents, $row->last_id),
                'role_id'         => self::int($row->role_id),
                'role'            => self::nameAt($names['role'], $row->role_id, $row->last_at),
                'verb'            => $row->verb,
                'write'           => (bool) $row->writes,
                'service'         => $row->service_name,
                'table'           => $row->table_name,
                'reason'          => $row->reason,
                'refused_service' => $row->refused_service ?? null,
                'refused_table'   => $row->refused_table ?? null,
                'calls'           => (int) $row->calls,
                'tests'           => (int) $row->tests,
                'last_id'         => (int) $row->last_id,
                'last_at'         => self::utc($row->last_at),
                'sampled'         => (bool) $row->sampled,
            ];
        }

        return ['counts' => $counts, 'refusals' => $refusals, 'refusals_truncated' => $more];
    }

    /** The filters of the list for one kind of calls. */
    private static function ofKind(array $filters): array
    {
        return match ($filters['kind'] ?? null) {
            self::REAL => ['console' => false],
            self::TEST => ['console' => true, 'lookup' => false],
            self::READ => ['lookup' => true],
            default    => [],
        } + $filters;
    }

    /**
     * How many calls of each kind there are, by outcome, whichever kind is listed: what tells them apart does not
     * apply, all other filters do. The outcomes add up to `all`. `write_checks` as in counts(); one that was
     * allowed counts as failed, as in the list.
     *
     * @param int[] $administrators
     * @return array<string, array<string, int|bool>>
     */
    private static function totals(array $filters, ?int $consoleApp, array $administrators): array
    {
        $kind = 'case when ' . self::lookupSql($consoleApp, $administrators) . " then '" . self::READ . "' when "
            . self::consoleSql($consoleApp) . " then '" . self::TEST . "' else '" . self::REAL . "' end";
        $query = self::filtered(array_diff_key($filters, array_flip(['outcome', 'console', 'lookup', 'write_check', 'before'])));
        if (isset($filters['personal']) && !isset($filters['column']) && $filters['personal'] !== Reads::NOT_KNOWN && self::details()) {
            Reads::ofKind($query, $filters['personal']);
        }
        $rows = $query->select(['outcome', 'status_code'])->selectRaw("$kind as kind_of_call, count(*) as calls")
            ->selectRaw('sum(case when ' . self::writeCheckSql() . ' then 1 else 0 end) as write_checks, max(case when ' . self::SAMPLED_SQL . ' then 1 else 0 end) as sampled')
            ->groupBy('outcome', 'status_code')->groupByRaw($kind)->get();

        $none = ['all' => 0] + array_fill_keys(CallOutcome::ALL, 0) + ['write_checks' => 0, 'sampled' => false];
        $totals = array_fill_keys(self::KINDS, $none);
        foreach ($rows as $row) {
            $of = &$totals[$row->kind_of_call];
            $of['all'] += (int) $row->calls;
            $of[self::outcome($row)] += (int) $row->calls;
            $of['write_checks'] += (int) $row->write_checks;
            $of['sampled'] = $of['sampled'] || (bool) $row->sampled;
            unset($of);
        }

        return $totals;
    }

    /** MCP tools/call requests, each with the data calls that carry its trace id. */
    public static function tools(array $filters, int $limit): array
    {
        $meta = [
            'next_before'    => null,
            'retention_days' => (int) config('mcp.audit_logging.retention_days', 90),
            'since'          => null,
            'refused_since'  => null,
        ];
        if (!empty($filters['counts'])) {
            $meta['totals'] = [self::REAL => ['all' => 0], self::TEST => ['all' => 0]];
        }
        if (!Schema::hasTable(self::MCP_LOG)) {
            return self::answer([], $meta);
        }

        $filters = self::ofKind($filters);
        $query = DB::table(self::MCP_LOG . ' as m')
            ->leftJoin('service as s', 's.id', '=', 'm.service_id')
            ->where('m.method', 'tools/call')
            ->select([
                'm.id', 'm.created_at', 'm.request_id', 'm.tool_name', 'm.app_id', 'm.user_id', 'm.role_id',
                'm.client_name', 'm.status', 'm.error_message', 'm.duration_ms', 's.name as server', 's.type as server_type',
            ]);
        self::withNotes($query);
        if (isset($filters['client_ip'])) {
            Schema::hasTable(ToolCallNotes::TABLE) ? $query->whereIn('n.client_ip', $filters['client_ip']) : $query->whereRaw('1 = 0');
        }
        foreach (['app_id' => 'm.app_id', 'user_id' => 'm.user_id', 'role_id' => 'm.role_id', 'trace_id' => 'm.request_id', 'server' => 's.name'] as $name => $column) {
            if (isset($filters[$name])) {
                $query->where($column, $filters[$name]);
            }
        }
        foreach (['app_id' => 'app', 'user_id' => 'user'] as $name => $table) {
            if (isset($filters[$name])) {
                GivenAgain::only($query, $table, $filters[$name], 'm.created_at', $filters['until'] ?? null);
            }
        }
        // In lower case, as isConsoleTrace() does: databases differ in what "like" ignores.
        $test = 'case when lower(m.request_id) like ?' . (ActivityLedger::knowsTests() ? '' : ' and 1 = 0') . ' then 1 else 0 end';
        if (!empty($filters['counts'])) {
            $all = clone $query;
            self::between($all, array_diff_key($filters, ['before' => 1]), 'm.id', 'm.created_at');
            $all->columns = null;
            $all->bindings['select'] = [];
            $sums = $all->selectRaw("count(*) as calls, sum($test) as tests", [ActivityLedger::CONSOLE_TRACE . '%'])->first();
            $meta['totals'] = [self::REAL => ['all' => (int) $sums->calls - (int) $sums->tests], self::TEST => ['all' => (int) $sums->tests]];
        }
        if (isset($filters['console'])) {
            $query->whereRaw("$test = ?", [ActivityLedger::CONSOLE_TRACE . '%', (int) $filters['console']]);
        }
        self::between($query, $filters, 'm.id', 'm.created_at');
        [$rows, $next] = self::pageOfTools($query, $filters['outcome'] ?? [], $limit);
        $names = self::names($rows);
        $recorded = self::recorded();

        $entries = [];
        foreach ($rows as $row) {
            [$made, $outcome] = [$row->made, $row->outcome];
            // The message of the data call says most; without one, the tool failed before it made
            // a call, and its own answer says why. The log only has "Tool returned an error result".
            $errors = array_filter(array_column($made, 'error'));
            $at = self::utc($row->created_at);
            $entries[] = [
                'id'          => (int) $row->id,
                'at'          => $at,
                'trace_id'    => $row->request_id,
                'tool'        => $row->tool_name,
                'server'      => $row->server,
                'app_id'      => self::int($row->app_id),
                'key_deleted' => self::isOfDeletedKey($row, $row->created_at, $names['app'], []),
                'caller'      => self::nameAt($names['app'], $row->app_id, $row->created_at) ?? self::nameAt($names['user'], $row->user_id, $row->created_at),
                'user_id'     => self::int($row->user_id),
                'role_id'     => self::int($row->role_id),
                'role'        => self::nameAt($names['role'], $row->role_id, $row->created_at),
                'client'      => $row->client ?? $row->client_name,
                'console'     => ActivityLedger::knowsTests() && ActivityLedger::isConsoleTrace($row->request_id),
                'arguments'   => match ($row->arguments ?? null) {
                    null    => null,
                    ''      => [],
                    default => explode(',', $row->arguments),
                },
                // For a call that made no data call, or not the one it was asked for.
                'asked'       => $row->asked ?? null,
                'outcome'     => $outcome,
                'error'       => match (true) {
                    $outcome === CallOutcome::FAILED => reset($errors) ?: $row->error ?? ErrorText::of($row->error_message),
                    $row->status === 'denied'        => ErrorText::of($row->error_message),
                    default                          => null,
                },
                'duration_ms' => (int) $row->duration_ms,
                // False: calls may have been made that this log does not have.
                'calls_known' => $made || self::wouldBeRecorded($row, $at, $recorded),
                'calls'       => array_map(fn (array $call) => array_diff_key($call, ['error' => true]), $made),
            ];
        }

        $since = self::utc(DB::table(self::MCP_LOG)->orderBy('id')->value('created_at'));

        return self::answer($entries, [
            'next_before'   => $next,
            'since'         => $since,
            // Whether a data call was refused is known from the ledger.
            'refused_since' => $since ? max($since, $recorded['refused_since']) : null,
        ] + $meta);
    }

    /**
     * What was really used: totals per key, role, API, table and method. Calls
     * of the admin interface are a number of their own (tests) and in no other;
     * what its pages read for themselves (look-ups) is in none at all.
     */
    public static function summary(array $filters): array
    {
        self::$builtIn = null;
        $from = $filters['since'] ?? Carbon::now()->subDays(self::SUMMARY_DAYS);
        $consoleApp = self::consoleAppId();
        $administrators = self::administrators();
        $test = self::consoleSql($consoleApp);
        $tried = "$test and not " . self::lookupSql($consoleApp, $administrators);
        $person = self::personSql();
        $groups = ['app_id', 'role_id', 'service_name', 'table_name', 'verb'];
        $groupsFound = self::divided(function () use ($filters, $from, $groups, $person, $test, $tried): Builder {
            $query = self::filtered(['since' => $from] + $filters);
            if (isset($filters['personal']) && !isset($filters['column']) && $filters['personal'] !== Reads::NOT_KNOWN && self::details()) {
                Reads::ofKind($query, $filters['personal']);
            }
            $query->select($groups)->selectRaw("$person as person_id")
                ->selectRaw("sum(case when $test then 0 else 1 end) as calls, sum(case when $tried then 1 else 0 end) as tests")
                ->selectRaw('max(id) as last_id, min(occurred_at) as first_any, min(case when ' . $test . ' then null else occurred_at end) as first_at')
                ->selectRaw("max(case when $test then null else occurred_at end) as last_at")
                ->selectRaw("max(case when $tried then occurred_at end) as last_test_at")
                // * 1.0: the sum of integers is an integer on SQL Server and can overflow
                ->selectRaw("sum(case when $test then 0 else row_count * 1.0 end) as row_total")
                ->selectRaw("max(case when $test then null when " . CallOutcome::sql(CallOutcome::REFUSED) . ' then id end) as last_refused_id')
                ->selectRaw("max(case when $test then 0 when " . self::SAMPLED_SQL . ' then 1 else 0 end) as sampled');
            // What is neither of these has failed.
            foreach ([CallOutcome::OK, CallOutcome::REFUSED, CallOutcome::LIMITED] as $outcome) {
                $query->selectRaw("sum(case when $test then 0 when " . CallOutcome::sql($outcome) . " then 1 else 0 end) as {$outcome}_calls");
            }

            return $query->groupBy($groups)->groupByRaw($person)
                ->orderByRaw("sum(case when $test then 0 else 1 end) desc")->orderByRaw('count(*) desc')->orderByRaw('max(id) desc')
                ->limit(self::MAX_SUMMARY + 1);
        }, 'person_id', "($person)");
        $truncated = $groupsFound->count() > self::MAX_SUMMARY;
        $groupsFound = $groupsFound->take(self::MAX_SUMMARY);

        $apps = self::namesOf('app', $groupsFound->pluck('app_id'));
        $people = self::namesOf('user', $groupsFound->pluck('person_id'));
        // Whatever is gone goes by the name on its last row.
        $lastNames = self::pluckIn(
            self::LEDGER,
            $groupsFound->filter(fn ($row) => $row->key_before || $row->person_before || self::pick($apps, $row->app_id) === null)->pluck('last_id'),
            'caller'
        );
        $refusals = self::findIn(
            self::LEDGER,
            $groupsFound->pluck('last_refused_id'),
            ['id', 'occurred_at', 'reason', ...self::details()]
        );

        $entries = [];
        foreach ($groupsFound as $row) {
            $refusal = self::pick($refusals, $row->last_refused_id);
            $key = $row->key_before ? null : self::pick($apps, $row->app_id);
            $human = $row->person_before ? null : self::pick($people, $row->person_id);
            $entries[] = [
                'app_id'          => self::int($row->app_id),
                // Its key was deleted, also when another one has the number now.
                'key_deleted'     => $row->app_id !== null && $key === null,
                'built_in'        => !$row->key_before && self::isBuiltIn($row->app_id),
                'user_id'         => self::int($row->person_id),
                // behind the admin interface's own key it is the person
                'caller'          => (self::int($row->app_id) === $consoleApp ? $human : null) ?? $key ?? $human ?? self::pick($lastNames, $row->last_id),
                'role_id'         => self::int($row->role_id),
                'service'         => $row->service_name,
                'table'           => $row->table_name,
                'verb'            => $row->verb,
                'ok'              => (int) $row->ok_calls,
                'refused'         => (int) $row->refused_calls,
                'limited'         => (int) $row->limited_calls,
                'failed'          => (int) $row->calls - (int) $row->ok_calls - (int) $row->refused_calls - (int) $row->limited_calls,
                'rows'            => (int) $row->row_total,
                'first_at'        => self::utc($row->first_at),
                'last_at'         => self::utc($row->last_at),
                'last_refused_at' => self::utc($refusal?->occurred_at),
                'last_reason'     => $refusal?->reason,
                'last_refused_service' => $refusal->refused_service ?? null,
                'last_refused_table'   => $refusal->refused_table ?? null,
                // calls of the admin interface, in none of the numbers above
                'tests'           => (int) $row->tests,
                'last_test_at'    => self::utc($row->last_test_at),
                // what is neither a call nor a test was only read by a page
                'lookup'          => (int) $row->calls === 0 && (int) $row->tests === 0,
                // some of the calls stand for more than one: the counts are a minimum
                'sampled'         => (bool) $row->sampled,
            ];
        }

        return self::answer(
            $entries,
            ['from' => self::utc($from)] + self::recorded() + ['truncated' => $truncated]
        );
    }

    /**
     * The addresses a key was used from, the one used last first. Calls of the
     * admin interface are counted on their own (tests). Calls from before
     * addresses were kept, or while they were not, are only a number.
     *
     * Reads nothing but the index agent_activity_ledger_app_address_index; a
     * column that is not in it would make this slow for a busy key. Only where a
     * deleted key had the same number the reason is looked at as well.
     */
    public static function addresses(array $filters, int $limit): array
    {
        $test = self::consoleSql(null);
        $real = "case when $test then null else occurred_at end";
        $refused = CallOutcome::REFUSED;
        $ofKey = function () use ($filters): Builder {
            $query = DB::table(self::LEDGER)->where('app_id', $filters['app_id']);
            GivenAgain::only($query, 'app', $filters['app_id'], 'occurred_at', $filters['until'] ?? null, 'reason');
            self::between($query, $filters, 'id', 'occurred_at');

            return $query;
        };
        // Rows with an address always have an outcome.
        $found = $ofKey()->whereNotNull('client_ip')->select('client_ip')
            ->selectRaw("min($real) as first_at, max($real) as last_at, max(occurred_at) as last_seen")
            ->selectRaw("sum(case when $test then 0 else 1 end) as calls, sum(case when $test then 1 else 0 end) as tests")
            ->selectRaw("sum(case when $test then 0 when outcome = '$refused' then 1 else 0 end) as refused")
            ->groupBy('client_ip')->orderByRaw('max(occurred_at) desc')->orderBy('client_ip')
            ->limit($limit + 1)
            ->get();

        $without = $ofKey()->whereNull('client_ip')
            ->selectRaw("sum(case when $test then 0 else 1 end) as calls, max($real) as last_at")->first();

        $entries = [];
        foreach ($found->take($limit) as $row) {
            $entries[] = [
                'address'  => $row->client_ip,
                'first_at' => self::utc($row->first_at),
                'last_at'  => self::utc($row->last_at),
                'calls'    => (int) $row->calls,
                'refused'  => (int) $row->refused,
                'tests'    => (int) $row->tests,
            ];
        }

        return self::answer($entries, [
            'since'          => RecordedSince::calls(),
            'retention_days' => (int) config('df-agents.ledger.retention_days', 90),
            'retention_setting' => self::RETENTION_SETTING,
            // Whether addresses are being recorded at present.
            'recorded'       => (bool) config('df-agents.ledger.client_ip', true),
            // Calls of this key whose address is not known.
            'without_address' => ['calls' => (int) $without->calls, 'last_at' => self::utc($without->last_at)],
            'truncated'      => $found->count() > $limit,
        ]);
    }

    /**
     * The services whose calls end with a server error (5xx) and none was answered since, with the time of the first
     * of these calls. Calls of the admin interface count: they reach the service as others do. A service that failed
     * and was not called since is one of them; `last_at` says when that was.
     */
    public static function failing(array $filters, int $limit): array
    {
        $from = $filters['since'] ?? Carbon::now()->subDays(self::SUMMARY_DAYS);
        $failed = fn (): Builder => DB::table(self::LEDGER)->where('outcome', CallOutcome::FAILED)->where('status_code', '>=', 500);
        $found = $failed()->where('occurred_at', '>=', self::stored($from))
            ->when(isset($filters['until']), fn (Builder $q) => $q->where('occurred_at', '<=', self::stored($filters['until'])))
            ->when(isset($filters['service']), fn (Builder $q) => $q->where('service_name', $filters['service']))
            ->whereIn('service_name', DB::table('service')->selectRaw('lower(name)'))
            ->groupBy('service_name')->orderByRaw('max(id) desc')->limit(self::MAX_FAILING + 1)
            ->select('service_name')->selectRaw('max(id) as last_id')->get();
        $entries = [];
        foreach ($found->take(self::MAX_FAILING) as $row) {
            $answered = fn (): Builder => DB::table(self::LEDGER)->where('outcome', CallOutcome::OK)->where('service_name', $row->service_name);
            if (count($entries) === $limit || $answered()->where('id', '>', $row->last_id)->exists()) {
                continue;
            }
            $before = $answered()->orderByDesc('id')->first(['id', 'occurred_at']);
            $calls = fn (): Builder => $failed()->where('service_name', $row->service_name)->where('id', '>', $before->id ?? 0);
            $last = DB::table(self::LEDGER)->where('id', $row->last_id)->first(['occurred_at', 'status_code', 'error']);
            $entries[] = [
                'service'     => $row->service_name,
                'since'       => self::utc($calls()->orderBy('id')->value('occurred_at')),
                'last_at'     => self::utc($last->occurred_at),
                'status'      => (int) $last->status_code,
                'error'       => $last->error,
                'calls'       => $calls()->count(),
                // null: no answered call is in the log, which may have begun later
                'answered_at' => self::utc($before->occurred_at ?? null),
            ];
        }

        return self::answer($entries, [
            'since'          => RecordedSince::calls(),
            'retention_days' => (int) config('df-agents.ledger.retention_days', 90),
            'retention_setting' => self::RETENTION_SETTING,
        ]);
    }

    /** Whether the columns this report reads are there (the package's migrations have run). */
    public static function available(): bool
    {
        self::$notInterface = null;

        return ActivityLedger::isExtended();
    }

    /**
     * Adds the notes on each tool call (m) to a query on mcp_request_log. Until
     * the migration that makes their table has run, there are none.
     */
    private static function withNotes(Builder $query): Builder
    {
        return !Schema::hasTable(ToolCallNotes::TABLE) ? $query : $query
            ->leftJoin(ToolCallNotes::TABLE . ' as n', 'n.tool_call_id', '=', 'm.id')
            ->addSelect([
                'n.arguments', 'n.error', 'n.client', 'n.started_ms',
                ...(ToolCallNotes::knowsAsked() ? ['n.' . ToolCallNotes::ASKED] : []),
            ]);
    }

    /** @return string[] those of the ledger's newest columns that are there: all, or none before their migration */
    private static function details(): array
    {
        return ActivityLedger::hasDetails() ? ActivityLedger::DETAIL_COLUMNS : [];
    }

    private static function filtered(array $filters): Builder
    {
        $query = DB::table(self::LEDGER);
        $ofColumn = isset($filters['column']);
        foreach (self::COLUMNS as $name => $column) {
            if ($name === 'app_id' && ($filters[$name] ?? null) === 0) {
                $query->whereNull($column); // without a key
            } elseif (isset($filters[$name]) && !($ofColumn && in_array($name, ['service', 'table'], true))) {
                $query->where($column, $filters[$name]);
            }
        }
        if (isset($filters['slow'])) {
            $query->where('duration_ms', '>=', $filters['slow']);
        }
        foreach (['app_id' => 'app', 'user_id' => 'user'] as $name => $table) {
            if (!empty($filters[$name])) {
                GivenAgain::only($query, $table, $filters[$name], 'occurred_at', $filters['until'] ?? null, $table === 'app' ? 'reason' : null);
            }
        }
        self::between($query, $filters, 'id', 'occurred_at');
        if (isset($filters['client_ip'])) {
            $query->whereIn('client_ip', $filters['client_ip']);
        }
        if (isset($filters['admins'])) {
            self::whereAdministrators($query, $filters['admins']);
        }
        if (isset($filters['write_check'])) {
            $query->whereRaw(($filters['write_check'] ? '' : 'not ') . self::writeCheckSql());
        }
        if (isset($filters['agents'])) {
            self::whereAgents($query, $filters['agents']);
        }
        if (isset($filters['lookup'])) {
            $lookup = self::lookupSql(self::consoleAppId(), self::administrators());
            $query->whereRaw($filters['lookup'] ? $lookup : "not $lookup");
        }
        $personal = $filters['personal'] ?? null;
        if (($ofColumn || $personal !== null) && !self::details()) {
            return $query->whereRaw('1 = 0');
        }
        if ($ofColumn) {
            Reads::ofColumn($query, $filters['service'], $filters['table'], $filters['column'], $personal ?? Reads::ANY);
        } elseif ($personal === Reads::NOT_KNOWN) {
            Reads::ofKind($query, $personal);
        }

        return $query;
    }

    /** Calls signed in as an administrator, with a key or without, or all others. */
    private static function whereAdministrators(Builder $query, bool $admins): void
    {
        $ids = self::administrators();
        $admins
            ? $query->whereIn('user_id', $ids)
            : $query->where(fn (Builder $q) => $q->whereNull('user_id')->orWhereNotIn('user_id', $ids));
    }

    /** Leaves out the calls of the admin interface: tests, and what its pages read for themselves. */
    public static function withoutConsole(Builder $query): void
    {
        self::whereConsole($query, false, self::consoleAppId());
    }

    /** Calls through an MCP server or with the key of an agent, or all others. */
    private static function whereAgents(Builder $query, bool $agents): void
    {
        $byTool = Schema::hasTable(self::MCP_LOG)
            ? fn (Builder $q) => $q->selectRaw('1')->from(self::MCP_LOG . ' as t')
                ->whereColumn('t.request_id', self::LEDGER . '.trace_id')->where('t.method', 'tools/call')
            : null;
        if (!$agents) {
            $query->whereNull('agent_id');
            if ($byTool) {
                $query->whereNotExists($byTool);
            }

            return;
        }

        $query->where(function (Builder $q) use ($byTool): void {
            $q->whereNotNull('agent_id');
            if ($byTool) {
                $q->orWhereExists($byTool);
            }
        });
    }

    /** Condition: made by the admin interface, by the label or with its own key. */
    private static function consoleSql(?int $consoleApp): string
    {
        $true = DB::connection()->getDriverName() === 'pgsql' ? 'true' : '1';

        // Never null: a "not" in front has to work as well.
        return "(case when console = $true" . ($consoleApp === null ? '' : ' or ' . self::ownKeySql($consoleApp)) . ' then 1 else 0 end = 1)';
    }

    /** Condition: with the key of the admin interface, and not by somebody who is no administrator. */
    private static function ownKeySql(int $consoleApp): string
    {
        return "(app_id = $consoleApp" . (self::knowsNotInterface() ? ' and ' . ActivityLedger::NOT_INTERFACE . ' is null' : '') . ')';
    }

    /** The same for a row. */
    private static function isOwnKey(object $row, ?int $consoleApp): bool
    {
        return $consoleApp !== null && (int) $row->app_id === $consoleApp && empty($row->{ActivityLedger::NOT_INTERFACE});
    }

    private static function knowsNotInterface(): bool
    {
        return self::$notInterface ??= ActivityLedger::knowsNotInterface();
    }

    /**
     * Condition: the admin interface asked whether a role may write, with a write that has no record. The
     * role is looked at first: a refusal says no, and that the record is missing says yes. Nothing was
     * written, and nothing has failed.
     *
     * Never null: a "not" in front has to work as well.
     */
    private static function writeCheckSql(): string
    {
        return '(case when ' . self::consoleSql(null) . " and verb in ('POST', 'PUT', 'PATCH', 'DELETE') and resource like '!_table/%' escape '!'"
            . " and coalesce(query_shape, '') in ('', 'records=0')"
            . " and (reason = '" . Refusal::NOT_ALLOWED . "' or (status_code = 400 and error like '" . self::NO_RECORD . "%')) then 1 else 0 end = 1)";
    }

    /** The same for a row: allowed, refused, or null for every other call. */
    private static function writeCheck(object $row): ?string
    {
        if (!$row->console || !in_array($row->verb, ['POST', 'PUT', 'PATCH', 'DELETE'], true) || !str_starts_with((string) $row->resource, '_table/')
            || !in_array((string) $row->query_shape, ['', 'records=0'], true)
        ) {
            return null;
        }

        return match (true) {
            $row->reason === Refusal::NOT_ALLOWED => 'refused',
            (int) $row->status_code === 400 && str_starts_with((string) $row->error, self::NO_RECORD) => 'allowed',
            default => null,
        };
    }

    /**
     * Condition: a page of the admin interface read this for itself, with the
     * session of an administrator: rows, or the tool list of an MCP server
     * (POST /{server}/rpc). What changes something, a tool that somebody tried
     * (by its trace id) and a call with another key are tests. What other
     * people do is a call like all others or a test.
     *
     * Never null: a "not" in front has to work as well.
     *
     * @param int[] $administrators
     */
    private static function lookupSql(?int $consoleApp, array $administrators): string
    {
        if (!$administrators) {
            return '(1 = 0)';
        }

        return '(case when user_id in (' . implode(',', $administrators) . ')'
            . ' and (' . ($consoleApp === null ? '' : self::ownKeySql($consoleApp) . ' or ') . '(app_id is null and ' . self::consoleSql(null) . '))'
            . " and (verb = 'GET' or resource = '" . self::TOOL_LIST . "')"
            . " and lower(trace_id) not like '" . ActivityLedger::CONSOLE_TRACE . "%' then 1 else 0 end = 1)";
    }

    /** The same for a row. */
    private static function isLookup(object $row, ?int $consoleApp, array $administrators): bool
    {
        return in_array(self::int($row->user_id), $administrators, true)
            && ($row->app_id === null ? (bool) $row->console : self::isOwnKey($row, $consoleApp))
            && ($row->verb === 'GET' || $row->resource === self::TOOL_LIST)
            && !ActivityLedger::isConsoleTrace($row->trace_id);
    }

    /** @return array<string, mixed> what an entry says of the answered fields and of the refusal; null = not known */
    private static function fieldsAndRefusal(object $row): array
    {
        return [
            'masked_fields'   => PersonalFields::read($row->masked_fields ?? null),
            'real_fields'     => PersonalFields::read($row->real_fields ?? null),
            'none_fields'     => PersonalFields::read($row->none_fields ?? null),
            'no_rows'         => NoRows::read($row->no_rows ?? null),
            'refused_service' => $row->refused_service ?? null,
            'refused_table'   => $row->refused_table ?? null,
        ];
    }

    /**
     * Whether the data calls of a tool call would be in the ledger, had it made
     * any: refused ones are only known from some time on, and those of the
     * server for the System API are never recorded.
     */
    private static function wouldBeRecorded(object $toolCall, ?string $at, array $recorded): bool
    {
        $since = $recorded[$toolCall->status === 'success' ? 'since' : 'refused_since'];

        return $toolCall->server_type !== 'system_mcp' && $toolCall->request_id !== null
            && $since !== null && $at >= $since;
    }

    private static function between(Builder $query, array $filters, string $id, string $date): void
    {
        if (isset($filters['before'])) {
            $query->where($id, '<', $filters['before']);
        }
        if (isset($filters['since'])) {
            $query->where($date, '>=', self::stored($filters['since']));
        }
        if (isset($filters['until'])) {
            $query->where($date, '<=', self::stored($filters['until']));
        }
    }

    /** Only the calls of the admin interface (by their label, or with its own key), or all others. */
    private static function whereConsole(Builder $query, bool $console, ?int $consoleApp): void
    {
        if ($console) {
            $query->where(function (Builder $q) use ($consoleApp): void {
                $q->where('console', true);
                if ($consoleApp !== null) {
                    $q->orWhereRaw(self::ownKeySql($consoleApp));
                }
            });

            return;
        }

        self::withoutLabel($query);
        if ($consoleApp !== null) {
            $query->where(function (Builder $q) use ($consoleApp): void {
                $q->whereNull('app_id')->orWhere('app_id', '<>', $consoleApp);
                if (self::knowsNotInterface()) {
                    $q->orWhereNotNull(ActivityLedger::NOT_INTERFACE);
                }
            });
        }
    }

    /**
     * Nearly all rows are without the label. Written this way no database takes
     * the index on it, and reads and sorts them all, to find a page of them.
     */
    private static function withoutLabel(Builder $query): Builder
    {
        return $query->whereRaw('coalesce(console, ?) = ?', [false, false]);
    }

    /** @return int[] ids of the administrators */
    public static function administrators(): array
    {
        return DB::table('user')->where('is_sys_admin', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The person who is the caller: behind a key it does not matter which person used it, without one, or with the
     * one of the admin interface, the person is the caller.
     */
    public static function personSql(): string
    {
        $consoleApp = self::consoleAppId();

        return 'case when app_id is null' . ($consoleApp === null ? '' : " or app_id = $consoleApp") . ' then user_id end';
    }

    /** Whether a call came with a key DreamFactory has for its own pages: the admin interface, the API docs, the file manager. */
    private static function isBuiltIn(mixed $appId): bool
    {
        if ($appId === null) {
            return false;
        }
        self::$builtIn ??= DB::table('app')->whereIn('name', self::BUILT_IN_APPS)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return in_array((int) $appId, self::$builtIn, true);
    }

    public static function consoleAppId(): ?int
    {
        return self::int(DB::table('app')->where('name', ActivityLedger::CONSOLE_APP)->value('id'));
    }

    /** The last row from before the outcome column, null when there is none (any more). */
    private static function lastWithoutOutcome(): ?int
    {
        return self::int(DB::table(self::LEDGER)->whereNull('outcome')->max('id'));
    }

    /** @return array{since: ?string, refused_since: ?string, fields_since: ?string} RecordedSince, in the words of this answer */
    private static function recorded(): array
    {
        ['calls' => $since, 'refused' => $refused, 'columns' => $columns] = RecordedSince::all();

        return ['since' => $since, 'refused_since' => $refused, 'fields_since' => $columns];
    }

    /**
     * One page of calls, newest first.
     *
     * @return array{0: Collection, 1: ?int} as page()
     */
    private static function pageOfCalls(array $filters, int $limit, ?int $consoleApp, ?int $lastOld): array
    {
        $query = self::filtered($filters);
        $console = $filters['console'] ?? null;
        // filtered() has done it for a single column and for calls that do not say what they answered
        $kinds = isset($filters['personal']) && !isset($filters['column']) && $filters['personal'] !== Reads::NOT_KNOWN
            ? PersonalFields::valuesWith($filters['personal']) : [];
        if ($kinds && !self::details()) {
            return self::page(collect(), $limit);
        }
        $outcomes = $filters['outcome'] ?? [];
        if (count($outcomes) === count(CallOutcome::ALL)) {
            $outcomes = [];
        }
        if ($console !== null && ($kinds || $outcomes || !$console || isset($filters['slow']))) {
            self::whereConsole($query, $console, $consoleApp);
        }
        if (isset($filters['slow'])) {
            return self::slowest($kinds ? $query->whereIn('personal', $kinds) : $query, $outcomes, $limit);
        }
        if ($outcomes) {
            return self::withOutcome($kinds ? $query->whereIn('personal', $kinds) : $query, $outcomes, $limit, $lastOld);
        }

        $queries = [$query];
        if ($kinds) {
            $queries = array_map(fn (int $kind) => (clone $query)->where('personal', $kind), $kinds);
        } elseif ($console === true) {
            $queries = [(clone $query)->where('console', true)];
            if ($consoleApp !== null) {
                $queries[] = self::withoutLabel($query->whereRaw(self::ownKeySql($consoleApp)));
            }
        }

        return self::page(self::newest($queries, $limit), $limit);
    }

    /**
     * The calls that took longest, the longest first. There is one page of them: pages go by id.
     *
     * @return array{0: Collection, 1: null}
     */
    private static function slowest(Builder $query, array $outcomes, int $limit): array
    {
        if ($outcomes) {
            $query->where(function (Builder $any) use ($outcomes): void {
                foreach ($outcomes as $outcome) {
                    $any->orWhereRaw(CallOutcome::sql($outcome));
                }
            });
        }

        return [$query->orderByDesc('duration_ms')->orderByDesc('id')->limit($limit)->get(), null];
    }

    /**
     * The newest rows of several queries together, one more than fit on the
     * page. Each query can walk one index from its end; an IN or OR would read
     * and sort everything that matches.
     *
     * @param Builder[] $queries no two of which find the same row
     */
    private static function newest(array $queries, int $limit): Collection
    {
        $rows = collect();
        foreach ($queries as $query) {
            $rows = $rows->concat($query->orderByDesc('id')->limit($limit + 1)->get());
        }

        return $rows->sortByDesc('id')->values();
    }

    /**
     * One page of calls with one of $outcomes.
     *
     * The outcome of older rows is read from their status code, which no index
     * covers, so one page looks through a limited number of them. It can hold
     * fewer rows than asked for, even none, and still say where to go on.
     *
     * @return array{0: Collection, 1: ?int} as page()
     */
    private static function withOutcome(Builder $query, array $outcomes, int $limit, ?int $lastOld): array
    {
        $rows = self::newest(
            array_map(fn (string $outcome) => (clone $query)->where('outcome', $outcome), $outcomes),
            $limit
        );
        if ($lastOld === null || ($rows->count() > $limit && $rows[$limit]->id > $lastOld)) {
            return self::page($rows, $limit);
        }

        // Without a condition on the outcome, for which databases choose slower ways to read these rows.
        $old = $query->where('id', '<=', $lastOld)->orderByDesc('id')->limit(self::MAX_OLD_ROWS + 1)
            ->get(['id', 'status_code', 'outcome']);
        // The first one that has to wait for the next page.
        $waiting = $old->count() > self::MAX_OLD_ROWS ? (int) $old->pop()->id : null;
        $found = $old->filter(fn (object $row) => $row->outcome === null && in_array(self::outcome($row), $outcomes, true));
        $rows = $rows->where('id', '>', $waiting ?? 0)
            ->concat(self::findIn(self::LEDGER, $found->pluck('id')->take($limit + 1)))
            ->sortByDesc('id')->values();
        [$page, $next] = self::page($rows, $limit);

        return [$page, $next ?? ($waiting === null ? null : $waiting + 1)];
    }

    /**
     * One page of tool calls with one of $outcomes (none given: with any), each
     * with its data calls (made) and its outcome.
     *
     * mcp_request_log knows success, denied and error. An error whose data call
     * was refused counts as refused. Which tool call a data call belongs to is
     * worked out here (TraceLink), so the database only leaves out what cannot
     * match, and one page looks through a limited number of the others. Like
     * withOutcome(), it can hold fewer entries than asked for and still say
     * where to go on.
     *
     * @return array{0: Collection, 1: ?int} as page()
     */
    private static function pageOfTools(Builder $query, array $outcomes, int $limit): array
    {
        if ($outcomes) {
            self::whereToolOutcomePossible($query, $outcomes);
        }

        $found = collect();
        $last = null;
        for ($step = 0; $step < self::MAX_TOOL_STEPS; $step++) {
            $rows = (clone $query)->when($last !== null, fn (Builder $q) => $q->where('m.id', '<', $last))
                ->orderByDesc('m.id')->limit($limit + 1)->get();
            foreach ($rows as $row) {
                $row->request_id = TraceLink::id($row->request_id);
            }
            $calls = self::callsBehind($rows);
            foreach ($rows as $row) {
                $row->made = $calls[$row->id] ?? [];
                $row->outcome = match (true) {
                    $row->status === 'success' => CallOutcome::OK,
                    $row->status === 'denied',
                    in_array(CallOutcome::REFUSED, array_column($row->made, 'outcome'), true) => CallOutcome::REFUSED,
                    default                    => CallOutcome::FAILED,
                };
            }
            $found = $found->concat($outcomes ? $rows->whereIn('outcome', $outcomes, true) : $rows);
            if ($found->count() > $limit || $rows->count() <= $limit) {
                return self::page($found->values(), $limit);
            }
            $last = (int) $rows->last()->id;
        }

        return [$found->values(), $last];
    }

    /** Leaves out the tool calls that cannot have one of $outcomes. */
    private static function whereToolOutcomePossible(Builder $query, array $outcomes): void
    {
        $refusedCall = fn (Builder $q) => $q->selectRaw('1')->from(self::LEDGER)
            ->whereColumn(self::LEDGER . '.trace_id', 'm.request_id')
            ->whereRaw(CallOutcome::sql(CallOutcome::REFUSED));
        $query->where(function (Builder $any) use ($outcomes, $refusedCall): void {
            // "limited" does not occur here: nothing matches.
            $any->whereRaw('1 = 0');
            if (in_array(CallOutcome::OK, $outcomes, true)) {
                $any->orWhere('m.status', 'success');
            }
            if (in_array(CallOutcome::REFUSED, $outcomes, true)) {
                $any->orWhere('m.status', 'denied')
                    ->orWhere(fn (Builder $q) => $q->where('m.status', 'error')->whereExists($refusedCall));
            }
            if (in_array(CallOutcome::FAILED, $outcomes, true)) {
                $any->orWhere('m.status', 'error');
            }
        });
    }

    /**
     * The MCP tool behind each call of a page, found through the trace id both share.
     *
     * @return array<int, array{name: ?string, server: ?string, client: ?string, label: ?string}> by ledger id
     */
    private static function toolsBehind(Collection $rows): array
    {
        if ($rows->isEmpty() || !Schema::hasTable(self::MCP_LOG)) {
            return [];
        }

        $query = DB::table(self::MCP_LOG . ' as m')
            ->leftJoin('service as s', 's.id', '=', 'm.service_id')
            ->where('m.method', 'tools/call')
            ->whereBetween('m.created_at', [
                self::stored(Carbon::parse($rows->min('occurred_at'))->subSeconds(self::LOGGED_WITHIN)),
                self::stored(Carbon::parse($rows->max('occurred_at'))->addSeconds(self::LONGEST_TOOL_CALL)),
            ])
            ->orderByDesc('m.id')
            ->select(['m.request_id', 'm.created_at', 'm.tool_name', 'm.client_name', 'm.duration_ms', 's.name as server', 's.label as server_label']);
        $link = new TraceLink(self::withTraceIds(self::withNotes($query), 'm.request_id', $rows->pluck('trace_id')));

        $tools = [];
        foreach ($rows as $row) {
            $tool = $link->toolCall($row->trace_id, $row->occurred_at, self::int($row->started_ms ?? null));
            if ($tool !== null) {
                $tools[$row->id] = [
                    'name'   => $tool->tool_name,
                    'server' => $tool->server,
                    'client' => $tool->client ?? $tool->client_name,
                    'label'  => $tool->server_label,
                ];
            }
        }

        return $tools;
    }

    /** What the agent behind a tool is called: as its MCP server; null once that is deleted. */
    private static function agentOfTool(?array $tool): ?string
    {
        return ($tool['label'] ?? null) ?: ($tool['server'] ?? null);
    }

    /**
     * The agent behind some entries, for lists that have only their number.
     *
     * @return array<int, string> by ledger id
     */
    private static function agentsBehind(Collection $ids): array
    {
        $started = in_array('started_ms', self::details(), true) ? ['started_ms'] : [];
        $rows = collect(self::findIn(self::LEDGER, $ids, ['id', 'agent_id', 'trace_id', 'occurred_at', ...$started]))->values();
        $names = self::findIn('agents', $rows->pluck('agent_id'), ['id', 'name', 'created_date']);
        $tools = self::toolsBehind($rows);
        $agents = [];
        foreach ($rows as $row) {
            $agents[$row->id] = self::nameAt($names, $row->agent_id, $row->occurred_at) ?? self::agentOfTool($tools[$row->id] ?? null);
        }

        return array_filter($agents);
    }

    /**
     * The data calls behind each tool call of a page.
     *
     * @return array<int, array<array>> by mcp_request_log id, oldest call first
     */
    private static function callsBehind(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        // A client may use one trace id for all it does: only what was logged around these tool calls.
        $slowest = (int) ceil((int) $rows->max('duration_ms') / 1000);
        $around = [
            self::stored(Carbon::parse($rows->min('created_at'))->subSeconds($slowest + self::LOGGED_WITHIN)),
            self::stored(Carbon::parse($rows->max('created_at'))->addSeconds(self::LOGGED_WITHIN)),
        ];
        // With those that are not on this page, or a data call of theirs would go to one that is.
        $siblings = DB::table(self::MCP_LOG . ' as m')->where('m.method', 'tools/call')
            ->whereBetween('m.created_at', $around)
            ->orderByDesc('m.id')->select(['m.id', 'm.request_id', 'm.created_at', 'm.duration_ms']);
        $link = new TraceLink(
            self::withTraceIds(self::withNotes($siblings), 'm.request_id', $rows->pluck('request_id'))
                ->concat($rows)->keyBy('id')->sortBy('id')
        );
        $onPage = $rows->keyBy('id');

        $query = DB::table(self::LEDGER)->whereBetween('occurred_at', $around)->orderByDesc('id')->select([
            'id', 'trace_id', 'occurred_at', 'service_name', 'table_name', 'verb', 'status_code',
            'outcome', 'reason', 'row_count', 'query_shape', 'error', ...self::details(), ...(ActivityLedger::knowsByTool() ? [ActivityLedger::BY_TOOL] : []),
            ...(ActivityLedger::knowsNoneFields() ? [ActivityLedger::NONE_FIELDS] : []),
            ...(ActivityLedger::knowsNoRows() ? [ActivityLedger::NO_ROWS] : []),
        ]);

        $calls = [];
        foreach (self::withTraceIds($query, 'trace_id', $rows->pluck('request_id')) as $row) {
            $toolCall = $link->toolCall($row->trace_id, $row->occurred_at, self::int($row->started_ms ?? null));
            // A tool call that came through the API is there as a call to the MCP server.
            if ($toolCall === null || !$onPage->has($toolCall->id) || (in_array($toolCall->server_type, ['mcp', 'system_mcp'], true)
                && $row->service_name === strtolower($toolCall->server))
            ) {
                continue;
            }
            $calls[$toolCall->id][] = [
                'service' => $row->service_name,
                'table'   => $row->table_name,
                'verb'    => $row->verb,
                'status'  => (int) $row->status_code,
                'outcome' => self::outcome($row),
                'reason'  => $row->reason,
                'rows'    => self::int($row->row_count),
                'query'   => $row->query_shape,
                'error'   => $row->error,
                'by_tool' => !empty($row->by_tool),
            ] + self::fieldsAndRefusal($row);
        }

        return $calls;
    }

    /**
     * What a query sorted newest first finds for some trace ids, oldest first
     * for each of them. In small steps: from 200 values on MySQL plans by the
     * index statistics alone and may read the whole table.
     */
    private static function withTraceIds(Builder $query, string $column, Collection $traceIds): Collection
    {
        $rows = collect();
        // Strictly: PHP takes "1e3" and "1000" for the same.
        foreach ($traceIds->filter()->unique(null, true)->chunk(100) as $chunk) {
            $rows = $rows->concat((clone $query)->whereIn($column, $chunk->values()->all())->limit(self::MAX_TOOL_CALLS)->get());
        }

        return $rows->reverse();
    }

    /** @return array{0: Collection, 1: ?int} the page and the id the next one starts below */
    private static function page(Collection $rows, int $limit): array
    {
        $page = $rows->take($limit);

        return [$page, $rows->count() > $limit ? (int) $page->last()->id : null];
    }

    /** @return array<string, array<int, object>> name and created_date by id for every kind of id in $rows */
    private static function names(Collection $rows): array
    {
        $names = [];
        foreach (['app' => 'app', 'user' => 'user', 'role' => 'role', 'agent' => 'agents'] as $kind => $table) {
            $names[$kind] = self::findIn($table, $rows->pluck($kind . '_id'), ['id', 'name', 'created_date']);
        }

        return $names;
    }

    /** The name of what had this number at that time, null when it was deleted. */
    private static function nameAt(array $records, $id, $at): ?string
    {
        $record = self::pick($records, $id);

        return GivenAgain::isOf($record, $at) ? $record->name : null;
    }

    /** Whether the key of an entry was deleted, also when another one has its number now. */
    private static function isOfDeletedKey(object $row, $at, array $keys, array $oldKeys): bool
    {
        return $row->app_id !== null
            && (($row->reason ?? null) === Refusal::OLD_KEY && isset($oldKeys[$row->app_id]) || !GivenAgain::isOf(self::pick($keys, $row->app_id), $at));
    }

    /** See GivenAgain; asked only where a call with an old key is among the rows. */
    private static function oldKeysOfOthers(Collection $rows): array
    {
        return $rows->contains('reason', Refusal::OLD_KEY) ? GivenAgain::oldKeysOfOthers() : [];
    }

    /**
     * The groups a query finds, each about one key and one person: where some
     * entries are of a deleted one that had the same number, the query runs once
     * more with these apart (key_before, person_before).
     *
     * @param \Closure(): Builder $query with first_any, the time of the oldest entry of a group
     * @param string $person where a group has the number of the person
     * @param string|null $personSql the expression behind it, when it is not the column user_id
     */
    private static function divided(\Closure $query, string $person, ?string $personSql = null): Collection
    {
        $groups = $query()->get();
        $before = ['key_before' => GivenAgain::before('app', $groups, 'app_id'), 'person_before' => GivenAgain::before('user', $groups, $person, $personSql)];
        if (array_filter($before)) {
            $again = $query();
            foreach (array_filter($before) as $name => $condition) {
                $again->selectRaw("$condition as $name")->groupByRaw($condition);
            }
            $groups = $again->get();
        }

        return $groups->each(function (object $group) use ($before): void {
            foreach ($before as $name => $condition) {
                $group->$name = $condition !== null && $group->$name;
            }
        });
    }

    private static function namesOf(string $table, Collection $ids): array
    {
        return self::pluckIn($table, $ids, 'name');
    }

    private static function pluckIn(string $table, Collection $ids, string $column): array
    {
        return array_map(fn (object $row) => $row->$column, self::findIn($table, $ids, ['id', $column]));
    }

    /** @return array<int, object> by id */
    private static function findIn(string $table, Collection $ids, array $columns = ['*']): array
    {
        $rows = [];
        // SQL Server takes at most 2100 parameters in a statement.
        foreach ($ids->filter()->unique()->values()->chunk(1000) as $chunk) {
            $rows += DB::table($table)->whereIn('id', $chunk->all())->get($columns)->keyBy('id')->all();
        }

        return $rows;
    }

    private static function outcome(object $row): string
    {
        return $row->outcome ?? CallOutcome::fromStatus((int) $row->status_code);
    }

    /**
     * Calls without a known key or person are written at most once a minute
     * (ActivityLedger), so such a row can stand for several.
     */
    private static function isSampled(object $row): bool
    {
        return $row->outcome !== null && $row->user_id === null
            && ($row->app_id === null || $row->reason === Refusal::OLD_KEY);
    }

    /** Rows carry the application's time zone, the report UTC. */
    private static function utc($value): ?string
    {
        return empty($value) ? null : Carbon::parse($value)->utc()->format(self::DATE_FORMAT);
    }

    /** A time as the ledger keeps it. */
    public static function stored(Carbon $value): string
    {
        return $value->copy()->setTimezone(config('app.timezone', 'UTC'))->format(self::DATE_FORMAT);
    }

    /** The entry for an id that may be null. */
    private static function pick(array $values, $id): mixed
    {
        return $id === null ? null : ($values[$id] ?? null);
    }

    private static function int($value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function answer(array $entries, array $meta): array
    {
        return [config('df.resources_wrapper', 'resource') => $entries, 'meta' => $meta];
    }
}
