<?php

namespace DreamFactory\Core\Agents\Resources;

use DreamFactory\Core\Agents\Support\CallLog;
use DreamFactory\Core\Agents\Support\CallOutcome;
use DreamFactory\Core\Agents\Support\DayCount;
use DreamFactory\Core\Agents\Support\Reads;
use DreamFactory\Core\Agents\Support\RecordedSince;
use DreamFactory\Core\Agents\Support\RequestLogReport;
use DreamFactory\Core\Agents\Support\WeekReport;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Resources\BaseRestResource;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Carbon;

/**
 * Read-only log of data-plane calls for administrators:
 *
 *   GET system/request_log                 single calls, newest first
 *   GET system/request_log?view=tools      MCP tool calls with the data calls they made
 *   GET system/request_log?view=summary    totals per key, API, table and method
 *   GET system/request_log?view=addresses  where a key was used from (app_id)
 *   GET system/request_log?view=week       calls per caller and table in the last days
 *   GET system/request_log?view=recorded   nothing but meta.recorded_since: since when calls, refusals and columns are recorded
 *   GET system/request_log?view=log        lines of the application log that belong to one call (id or trace_id)
 *
 * Dates are UTC. Pages go by id: pass meta.next_before as `before`, and go on
 * until it is null. A page can hold fewer entries than asked for.
 */
class RequestLog extends BaseRestResource
{
    const DEFAULT_LIMIT = 50;
    const MAX_LIMIT = 200;

    const VIEW_CALLS = 'calls';
    const VIEW_TOOLS = 'tools';
    const VIEW_SUMMARY = 'summary';
    const VIEW_ADDRESSES = 'addresses';
    const VIEW_FAILING = 'failing';
    const VIEW_WEEK = 'week';
    const VIEW_RECORDED = 'recorded';
    const VIEW_LOG = 'log';

    /** With slow=true a call is slow from this many milliseconds on. */
    const SLOW_MS = 1000;

    /** The highest id the app, user, role and agent tables can hold on every system database. */
    const MAX_ID = 2147483647;

    /** Filters of each view; `outcome`, `console` and the dates are read separately. */
    const FILTERS = [
        self::VIEW_CALLS     => ['app_id', 'user_id', 'role_id', 'agent_id', 'service', 'table', 'verb', 'trace_id'],
        self::VIEW_TOOLS     => ['app_id', 'user_id', 'role_id', 'server', 'trace_id'],
        self::VIEW_SUMMARY   => ['app_id', 'user_id', 'role_id', 'agent_id', 'service', 'table', 'verb'],
        self::VIEW_ADDRESSES => ['app_id'],
        self::VIEW_FAILING   => ['service'],
        self::VIEW_WEEK      => ['app_id', 'role_id', 'service', 'table'],
        self::VIEW_RECORDED  => [],
        self::VIEW_LOG       => ['trace_id'],
    ];

    /**
     * @return array
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws NotFoundException
     */
    protected function handleGET()
    {
        // The log covers every key and person, so a role with access to parts of
        // the system service is not enough.
        if (!Session::isSysAdmin()) {
            throw new ForbiddenException('The request log is restricted to system administrators.');
        }
        if (!empty($this->resource)) {
            throw new NotFoundException("Resource '{$this->resource}' not found in the request log.");
        }

        $view = strtolower((string) $this->text('view', self::VIEW_CALLS));
        if (!isset(static::FILTERS[$view])) {
            throw new BadRequestException(
                "Invalid view '$view'. Use one of: " . implode(', ', array_keys(static::FILTERS)) . '.'
            );
        }
        $filters = $this->filters($view);
        $most = $view === self::VIEW_WEEK ? WeekReport::MAX_LIMIT : static::MAX_LIMIT;
        $limit = $this->number('limit', $view === self::VIEW_WEEK ? WeekReport::DEFAULT_LIMIT : static::DEFAULT_LIMIT);
        if ($limit < 1 || $limit > $most) {
            throw new BadRequestException("limit must be from 1 to $most.");
        }

        if ($view === self::VIEW_ADDRESSES && !isset($filters['app_id'])) {
            throw new BadRequestException('view=addresses needs an app_id.');
        }

        if (!RequestLogReport::available()) {
            throw new NotFoundException('The request log is not set up yet. Run the database migrations.');
        }

        if ($view === self::VIEW_WEEK) {
            return $this->week($filters, $limit);
        }
        if ($view === self::VIEW_LOG) {
            return $this->log($filters['trace_id'] ?? null);
        }

        $answer = match ($view) {
            self::VIEW_TOOLS     => RequestLogReport::tools($filters, $limit),
            self::VIEW_SUMMARY   => RequestLogReport::summary($filters),
            self::VIEW_ADDRESSES => RequestLogReport::addresses($filters, $limit),
            self::VIEW_FAILING   => RequestLogReport::failing($filters, $limit),
            self::VIEW_RECORDED  => [config('df.resources_wrapper', 'resource') => [], 'meta' => []],
            default              => RequestLogReport::calls($filters, $limit),
        };
        $answer['meta']['recorded_since'] = RecordedSince::all();
        $answer['meta']['views'] = $this->views();

        return $answer;
    }

    /** What the application log has about one call, without values. */
    private function log(?string $traceId): array
    {
        $id = $this->number('id');
        if (($id === null) === ($traceId === null)) {
            throw new BadRequestException('view=log needs the id of a call or a trace_id, one of them.');
        }
        [$lines, $meta] = CallLog::of($id, $traceId);

        return [config('df.resources_wrapper', 'resource') => $lines, 'meta' => $meta];
    }

    private function slow(): ?int
    {
        $value = $this->text('slow');
        if ($value === null || strtolower($value) === 'false') {
            return null;
        }

        return strtolower($value) === 'true' ? static::SLOW_MS : max(1, (int) $this->number('slow', null, static::MAX_ID));
    }

    /** @return string[] what this server can list */
    private function views(): array
    {
        return array_values(array_diff(array_keys(static::FILTERS), DayCount::available() ? [] : [self::VIEW_WEEK]));
    }

    private function week(array $filters, int $limit): array
    {
        $days = $this->number('days', WeekReport::DEFAULT_DAYS);
        if ($days < 1 || $days > DayCount::MAX_DAYS) {
            throw new BadRequestException('days must be from 1 to ' . DayCount::MAX_DAYS . '.');
        }
        $by = WeekReport::parts((string) $this->text('by', 'caller,table'))
            ?? throw new BadRequestException('by must be caller, service, table or day, or several of them, comma-delimited.');
        $offset = $this->number('offset', 0);
        if (!DayCount::available()) {
            throw new NotFoundException('The calls are not counted per day yet. Run the database migrations.');
        }
        $answer = WeekReport::of($days, $by, $filters, $limit, $offset);
        $answer['meta']['views'] = $this->views();

        return $answer;
    }

    /** @return array<string, mixed> only the parameters that were given */
    private function filters(string $view): array
    {
        $filters = [];
        foreach (static::FILTERS[$view] as $name) {
            $filters[$name] = str_ends_with($name, '_id') && $name !== 'trace_id'
                ? $this->number($name, null, static::MAX_ID)
                : $this->text($name);
        }
        // Recorded that way, whatever the call used.
        foreach (['service' => 'strtolower', 'server' => 'strtolower', 'verb' => 'strtoupper'] as $name => $case) {
            if (isset($filters[$name])) {
                $filters[$name] = $case($filters[$name]);
            }
        }
        if (in_array($view, [self::VIEW_CALLS, self::VIEW_TOOLS], true)) {
            $filters['before'] = $this->number('before');
            $filters['outcome'] = $this->outcomes();
            $filters['console'] = $this->yesOrNo('console');
            $filters['kind'] = $this->kindOfCalls($view);
            $filters['counts'] = $this->yesOrNo('counts');
        }
        if (in_array($view, [self::VIEW_CALLS, self::VIEW_SUMMARY], true)) {
            $filters['agents'] = $this->yesOrNo('agents');
            $filters['lookup'] = $this->yesOrNo('lookup');
            $filters['admins'] = $this->yesOrNo('admins');
            $filters['personal'] = $this->kindOfFields();
            $filters['column'] = $this->text('column');
            if ($filters['column'] !== null && (!isset($filters['service'], $filters['table']) || $filters['personal'] === Reads::NONE)) {
                throw new BadRequestException('column needs the service and the table it is in, and goes with personal='
                    . implode(', ', array_diff(Reads::kinds(), [Reads::NONE])) . ' only.');
            }
        }
        if ($view === self::VIEW_CALLS) {
            $filters['write_check'] = $this->yesOrNo('write_check');
            $filters['slow'] = $this->slow();
        }
        if (in_array($view, [self::VIEW_CALLS, self::VIEW_TOOLS, self::VIEW_SUMMARY], true)) {
            $filters['client_ip'] = $this->address();
        }
        if ($view === self::VIEW_WEEK) {
            return array_filter($filters, fn ($value) => $value !== null);
        }
        $filters['since'] = $this->date('since');
        $filters['until'] = $this->date('until');

        return array_filter($filters, fn ($value) => $value !== null);
    }

    private function text(string $name, ?string $default = null): ?string
    {
        $value = $this->request->getParameter($name);
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_scalar($value)) {
            throw new BadRequestException("$name must be a single value.");
        }
        if (!mb_check_encoding((string) $value, 'UTF-8') || str_contains((string) $value, "\0")) {
            throw new BadRequestException("$name must be valid UTF-8 text.");
        }

        return trim((string) $value);
    }

    private function number(string $name, ?int $default = null, int $max = PHP_INT_MAX): ?int
    {
        $value = $this->text($name);
        if ($value === null) {
            return $default;
        }
        if (!preg_match('/^\d{1,18}$/', $value)) {
            throw new BadRequestException("$name must be a whole number.");
        }
        if ((int) $value > $max) {
            throw new BadRequestException("$name must be at most $max.");
        }

        return (int) $value;
    }

    private function yesOrNo(string $name): ?bool
    {
        $value = $this->text($name);
        if ($value === null) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            ?? throw new BadRequestException("$name must be true or false.");
    }

    private function kindOfCalls(string $view): ?string
    {
        $kind = $this->text('kind');
        if ($kind === null) {
            return null;
        }
        $kinds = $view === self::VIEW_TOOLS ? [RequestLogReport::REAL, RequestLogReport::TEST] : RequestLogReport::KINDS;
        if (!in_array($kind = strtolower($kind), $kinds, true)) {
            throw new BadRequestException('kind must be one of: ' . implode(', ', $kinds) . '.');
        }

        return $kind;
    }

    private function kindOfFields(): ?string
    {
        $kind = $this->text('personal');
        if ($kind !== null && !in_array($kind = strtolower($kind), Reads::kinds(), true)) {
            throw new BadRequestException('personal must be one of: ' . implode(', ', Reads::kinds()) . '.');
        }

        return $kind;
    }

    /** @return string[]|null an address as it was given and in its short form, as which it is recorded */
    private function address(): ?array
    {
        $address = $this->text('client_ip');
        if ($address === null) {
            return null;
        }
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw new BadRequestException('client_ip must be a whole IPv4 or IPv6 address.');
        }

        return array_values(array_unique([$address, (string) inet_ntop(inet_pton($address))]));
    }

    private function date(string $name): ?Carbon
    {
        $value = $this->text($name);
        if ($value === null) {
            return null;
        }
        try {
            // Relative words ("yesterday") would mean something else on every page.
            if (preg_match('/^\d{4}-\d\d-\d\d/', $value)) {
                return Carbon::parse($value, 'UTC')->utc();
            }
        } catch (\Exception) {
        }
        throw new BadRequestException("$name must be a date such as 2026-01-31 or 2026-01-31 14:30:00 (UTC).");
    }

    /** @return string[]|null */
    private function outcomes(): ?array
    {
        $value = $this->text('outcome');
        if ($value === null) {
            return null;
        }
        $outcomes = array_values(array_unique(array_filter(array_map('trim', explode(',', strtolower($value))))));
        if ($unknown = array_diff($outcomes, CallOutcome::ALL)) {
            throw new BadRequestException(
                "Invalid outcome '" . reset($unknown) . "'. Use one or more of: " . implode(', ', CallOutcome::ALL) . '.'
            );
        }

        return $outcomes;
    }

    protected function getApiDocPaths()
    {
        $capitalized = camelize($this->getServiceName());
        $parameter = fn (string $name, string $description, array $schema) => [
            'name'        => $name,
            'in'          => 'query',
            'description' => $description,
            'schema'      => $schema,
        ];
        $string = ['type' => 'string'];
        $integer = ['type' => 'integer', 'format' => 'int64'];
        $date = ['type' => 'string', 'format' => 'date-time'];

        return [
            '/' . strtolower($this->name) => [
                'get' => [
                    'summary'     => 'Retrieve logged API calls, newest first.',
                    'description' =>
                        'Who called which service and table, and how it ended: ok, refused (with the reason), ' .
                        'limited or failed. Values from filters, bodies and error messages are never part of it. ' .
                        'view=tools lists MCP tool calls with the data calls each one made; view=summary adds up ' .
                        'the calls per key, service, table and method, and counts what was tried in the admin interface apart ' .
                        '(tests); view=addresses lists the addresses the key app_id was used from, and in meta.without_address how ' .
                        'many of its calls have none; view=failing lists the services whose calls end with a server error and none was ' .
                        'answered since, with the time of the first of these calls (since); view=week counts the calls of the last days per ' .
                        'caller and table, those of the admin interface left out: read, create, change and delete are the answered ones, and ' .
                        'callers have the names of system/rule_sheet. Its days are those of the time zone of the server. complete is false ' .
                        'while calls are still being counted: until live_from all are in the numbers. meta.views lists the views there are. meta.retention_days is how long a call is kept (0: ' .
                        'until somebody deletes it) and meta.retention_setting the setting of the server for it. ' .
                        'by_agent names the agent that made a call, also one that came through an MCP server with the key of an app. ' .
                        'by_tool marks the rows a tool read by itself, to calculate what the database does not. ' .
                        'refused_service and refused_table name what the role does not cover, for a call with related ' .
                        'records often another table than the one in the path. masked_fields and real_fields name the ' .
                        'personal data fields that were answered masked or as they are, and none_fields those of masked_fields that nothing came of; ' .
                        'null means it is not known. ' .
                        'no_rows names, for a call that found nothing, the covered columns it used: filter those whose condition was not ' .
                        'worked out ("*": the filter could not be read), compared those compared with the stored value and not with the ' .
                        'one the caller sees, link the related records that did not come and the column that links them. ' .
                        'Calls without a known key or person are written at most once a minute and marked sampled: ' .
                        'a count of them is a minimum. meta.since is the time of the oldest call kept, ' .
                        'meta.refused_since the time from which refused calls are known, meta.fields_since the time from which ' .
                        'calls say what they answered. meta.recorded_since has these three (calls, refused, columns) for every view but week, and ' .
                        'view=recorded answers nothing else. ' .
                        'view=log has the lines of the application log that belong to one call, given by id, or to a trace id: at, level and ' .
                        'message without values, and in meta.state whether there are any (found, none, not_recorded, not_marked, too_old, ' .
                        'elsewhere). slow lists the calls that took at least so many milliseconds, the longest first, on one page. ' .
                        'The reads of a personal column are outcome=ok, console=false with ' .
                        'service, table and column. key_deleted is true for calls with a key that was deleted since, ' .
                        'also when a new key got its number (app_id). built_in is true for calls with a key of DreamFactory\'s own pages: the admin ' .
                        'interface, the API docs and the file manager. In the counts, sampled_calls may stand for more than one ' .
                        'call each, all others are exact, and write_checks only asked whether a write is allowed. write_check says what a write without a record found out, with which the ' .
                        'admin interface asks whether a role may write: allowed or refused; nothing was written and nothing failed. Go on to the next page ' .
                        'while meta.next_before is not null, also after a page with fewer entries than asked for. ' .
                        'Dates are UTC.',
                    'operationId' => 'get' . $capitalized . 'RequestLog',
                    'parameters'  => [
                        $parameter('view', 'What to list.', $string + [
                            'enum'    => array_keys(static::FILTERS),
                            'default' => self::VIEW_CALLS,
                        ]),
                        $parameter('limit', 'Entries per page, at most ' . static::MAX_LIMIT . '; with view=week at most ' . WeekReport::MAX_LIMIT . ' and ' . WeekReport::DEFAULT_LIMIT . ' by default.', [
                            'type'    => 'integer',
                            'minimum' => 1,
                            'maximum' => WeekReport::MAX_LIMIT,
                            'default' => static::DEFAULT_LIMIT,
                        ]),
                        $parameter('slow', 'With view=calls: only calls that took this many milliseconds or more, the longest first; true for ' . static::SLOW_MS . '.', $string),
                        $parameter('id', 'With view=log: the call.', $integer),
                        $parameter('offset', 'With view=week: entries to leave out, for the next page while meta.count is higher.', $integer),
                        $parameter('days', 'With view=week: how many days, today included.', [
                            'type' => 'integer', 'minimum' => 1, 'maximum' => DayCount::MAX_DAYS, 'default' => WeekReport::DEFAULT_DAYS,
                        ]),
                        $parameter('by', 'With view=week: one entry for each caller, service, table or day, or for several of them, comma-delimited.', $string + ['default' => 'caller,table']),
                        $parameter('before', 'Only entries with a lower id: meta.next_before of the previous page.', $integer),
                        $parameter('since', 'Only calls at or after this time. view=summary and view=failing start 30 days ago by default.', $date),
                        $parameter('until', 'Only calls at or before this time.', $date),
                        $parameter(
                            'app_id',
                            'Calls with this API key; 0 for calls without one. When a deleted key had the same number, its calls are ' .
                            'listed only with an until from before the key was made.',
                            $integer
                        ),
                        $parameter('user_id', 'Calls by this person.', $integer),
                        $parameter('role_id', 'Calls with this role.', $integer),
                        $parameter('agent_id', 'Calls by this agent.', $integer),
                        $parameter('service', 'Calls to this service, by name.', $string),
                        $parameter('table', 'Calls to this table.', $string),
                        $parameter('verb', 'Calls with this method.', $string),
                        $parameter('outcome', 'Comma-delimited: ' . implode(', ', CallOutcome::ALL) . '.', $string),
                        $parameter('trace_id', 'Calls with this trace id.', $string),
                        $parameter(
                            'client_ip',
                            'Calls from this address, IPv4 or IPv6. With view=calls, view=tools and view=summary; meta.counts, ' .
                            'meta.totals and meta.refusals are about them as well.',
                            $string
                        ),
                        $parameter('server', 'With view=tools: only this MCP service, by name.', $string),
                        $parameter(
                            'console',
                            'Calls the admin interface made itself: false leaves them out, true lists only those. ' .
                            'Without it, all calls are listed. Not with view=summary, which counts them apart.',
                            ['type' => 'boolean']
                        ),
                        $parameter(
                            'kind',
                            'real: calls that did not come from the admin interface; test: what somebody tried or changed there, ' .
                            'also when it was refused or only asked whether a write is allowed; read: what its pages read for an ' .
                            'administrator. Every call is one of them. With view=calls, and without read with view=tools.',
                            $string + ['enum' => RequestLogReport::KINDS]
                        ),
                        $parameter(
                            'lookup',
                            'What the pages of the admin interface read for an administrator, and nothing that was tried ' .
                            'or changed there: false leaves it out, true lists only that. With view=calls and view=summary.',
                            ['type' => 'boolean']
                        ),
                        $parameter(
                            'agents',
                            'Calls through an MCP server or with the key of an agent: true lists only those, false all ' .
                            'others. With view=calls and view=summary.',
                            ['type' => 'boolean']
                        ),
                        $parameter(
                            'personal',
                            'Only calls that answered with personal data fields that were masked, or real, or any of the two, or ' .
                            'with none; not_known: calls that read records without a note of what they held. With view=calls and view=summary.',
                            $string + ['enum' => Reads::kinds()]
                        ),
                        $parameter(
                            'column',
                            'Only calls whose answer held this personal column of the table, also as related records of another ' .
                            'table. Needs service and table; personal narrows it down. With view=calls and view=summary.',
                            $string
                        ),
                        $parameter(
                            'admins',
                            'Calls signed in as an administrator: true lists only those, false all others. With view=calls and view=summary.',
                            ['type' => 'boolean']
                        ),
                        $parameter(
                            'write_check',
                            'Writes without a record, with which the admin interface asks whether a role may write: false leaves ' .
                            'them out, true lists only those. With view=calls.',
                            ['type' => 'boolean']
                        ),
                        $parameter(
                            'counts',
                            'true adds meta.counts, how many calls there are with each outcome and in all, and how many of them the ' .
                            'admin interface made (tests), and meta.refusals, the refused ones by caller, method, table and reason with writes first (last_by_agent: the agent behind the last of them). ' .
                            'All filters but outcome, console and before apply, so the outcomes add up to all, and with write_check=false ' .
                            'each number is what the list has with that outcome. Also adds meta.totals, the same outcomes for each kind ' .
                            'on its own, whichever kind is listed: console, lookup and write_check do not apply to them either. ' .
                            'With view=tools only meta.totals, the number of tool calls of each kind.',
                            ['type' => 'boolean']
                        ),
                    ],
                    'responses'   => [
                        '200' => [
                            'description' => 'Logged calls',
                            'content'     => ['application/json' => ['schema' => ['type' => 'object']]],
                        ],
                    ],
                ],
            ],
        ];
    }

    protected function getApiDocRequests()
    {
        return [];
    }

    protected function getApiDocResponses()
    {
        return [];
    }

    protected function getApiDocSchemas()
    {
        return [];
    }
}
