<?php

namespace DreamFactory\Core\Agents\Http\Middleware;

use Closure;
use DreamFactory\Core\Agents\Models\Agent;
use DreamFactory\Core\Agents\Support\CallLog;
use DreamFactory\Core\Agents\Support\CallOutcome;
use DreamFactory\Core\Agents\Support\ErrorText;
use DreamFactory\Core\Agents\Support\NoRows;
use DreamFactory\Core\Agents\Support\PersonalFields;
use DreamFactory\Core\Agents\Support\QueryShape;
use DreamFactory\Core\Agents\Support\Refusal;
use DreamFactory\Core\Agents\Support\Text;
use DreamFactory\Core\Agents\Support\ToolCallNotes;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use ServiceManager;

/**
 * The semantic ledger recorder: every data-plane call writes one row — who
 * (agent → owner → role/app, and the name of the key or person at the time),
 * what (verb, service, table, the shape of the query), and how it ended (ok,
 * refused and why, limited, failed; status, row count, duration) — joined to
 * everything else by the platform trace id. system/request_log reads it.
 *
 * Prepended to the df.api group, so it wraps auth_check, access_check and the
 * limits: calls they answer return through here like all others.
 *
 * handle() only takes the time. The row is put together and written in
 * terminate(), after the response is sent, so no caller waits for it. A call
 * that never gets there (the client hung up while the answer was being sent, or
 * PHP stopped at a time or memory limit) is written by a shutdown function.
 *
 * No value from a filter, a body or an error message is stored: see QueryShape
 * and ErrorText.
 */
class ActivityLedger
{
    public const TABLE = 'agent_activity_ledger';

    /**
     * How the trace id of a test in the admin interface begins. Tests are recognised by a mark the server issues
     * (df-core TestMark); an id that begins so without one is never stored. Rows from before that stay as they are.
     */
    public const CONSOLE_TRACE = 'console-';

    /**
     * Sent with the value 1 by an MCP server for rows a tool reads by itself, to calculate what the database
     * does not. The report shows it for the data calls of a tool.
     */
    public const BY_TOOL_HEADER = 'X-DreamFactory-By-Tool';
    public const BY_TOOL = 'by_tool';

    /** The built-in app of the admin interface. */
    public const CONSOLE_APP = 'admin';

    /** On calls with the key of that app that no administrator made. */
    public const NOT_INTERFACE = 'not_interface';

    /** Those of `masked_fields` that nothing came of. */
    public const NONE_FIELDS = 'none_fields';

    /** The covered columns a filter or a link used in a call that found nothing. */
    public const NO_ROWS = 'no_rows';

    /** Services that are UI/system chatter, not data-plane operations. */
    private const EXCLUDED_SERVICES = ['system', 'api_docs', 'logs', 'user'];

    /** Columns of later migrations; absent until those have run. */
    private const OUTCOME_COLUMNS = ['outcome', 'reason', 'error', 'query_shape', 'client_ip', 'caller', 'console'];
    public const DETAIL_COLUMNS = ['masked_fields', 'real_fields', 'personal', 'refused_service', 'refused_table', 'started_ms'];

    /**
     * Calls without a known key or person are sampled: one row per address,
     * service and reason (and app, for a key that was replaced or deleted) in
     * this many seconds, and no more than this many rows for all of them.
     */
    private const ANONYMOUS_SECONDS = 60;
    private const ANONYMOUS_ROWS = 60;

    private const MAX_BODY_BYTES = 8_000_000;

    // Request attributes that carry the state of a call to terminate().
    private const STARTED = 'df.ledger.started';
    private const STARTED_MS = 'df.ledger.started_ms';
    private const FINISHED = 'df.ledger.finished';
    private const RESPONSE = 'df.ledger.response';
    private const ADMITTED = 'df.ledger.admitted';
    private const REASON = 'df.ledger.reason';
    private const DONE = 'df.ledger.done';

    public function handle(Request $request, Closure $next)
    {
        $state = $request->attributes;
        $state->set(self::STARTED, hrtime(true));
        $state->set(self::STARTED_MS, $startedMs = (int) round(microtime(true) * 1000));
        CallLog::begins($startedMs);
        self::isTest($request); // the mark is out of the headers from here on
        if (PHP_SAPI !== 'cli') {
            register_shutdown_function(fn () => $this->record($request, $state->get(self::RESPONSE)));
        }

        $response = $next($request);

        $state->set(self::FINISHED, hrtime(true));
        $state->set(self::RESPONSE, $response);

        return $response;
    }

    public function terminate(Request $request, $response): void
    {
        $this->record($request, $response);
    }

    /** The access check let this call through; what refuses it from now on is something else. */
    public static function admitted(Request $request): void
    {
        $request->attributes->set(self::ADMITTED, true);
    }

    /** A middleware refuses this call for a reason it knows best (one of Refusal's). */
    public static function turnedAway(Request $request, string $reason): void
    {
        $request->attributes->set(self::REASON, $reason);
    }

    private function record(Request $request, $response): void
    {
        $state = $request->attributes;
        if ($state->get(self::DONE) || !$state->has(self::STARTED)) {
            return;
        }
        $state->set(self::DONE, true);

        try {
            // Browsers ask with OPTIONS before a call from another site; the call itself follows.
            if ($request->isMethod('OPTIONS') && $request->headers->has('Access-Control-Request-Method')) {
                return;
            }
            [$service, $resource] = $this->target($request);
            if ($service === null || in_array($service, self::EXCLUDED_SERVICES, true)) {
                return;
            }
            $row = $this->describe($request, $response, $service, $resource);
            if ($row !== null) {
                $this->write($row, (bool) $state->get(self::ADMITTED));
                ToolCallNotes::dataCallWritten($request, $row);
                CallLog::ended($row);
            }
        } catch (\Throwable $e) {
            // The ledger must never break the request path.
            try {
                Log::warning('agent_activity_ledger write failed: ' . $e->getMessage());
            } catch (\Throwable) {
            }
        }
    }

    /** Whether the migration that added how a call ended has run. */
    public static function isExtended(): bool
    {
        return Schema::hasColumns(self::TABLE, self::OUTCOME_COLUMNS);
    }

    /** Whether the one that added fields and refusals has run as well. */
    public static function hasDetails(): bool
    {
        return Schema::hasColumns(self::TABLE, self::DETAIL_COLUMNS);
    }

    /** Whether the one that added the reads a tool makes by itself has run. */
    public static function knowsByTool(): bool
    {
        return Schema::hasColumn(self::TABLE, self::BY_TOOL);
    }

    /** Whether the one that tells apart who used the key of the admin interface has run. */
    public static function knowsNotInterface(): bool
    {
        return Schema::hasColumn(self::TABLE, self::NOT_INTERFACE);
    }

    /** Whether the one that tells apart what came covered and what did not come has run. */
    public static function knowsNoneFields(): bool
    {
        return Schema::hasColumn(self::TABLE, self::NONE_FIELDS);
    }

    /** Whether the one that keeps why a call found nothing has run. */
    public static function knowsNoRows(): bool
    {
        return Schema::hasColumn(self::TABLE, self::NO_ROWS);
    }

    /** Whether the server knows tests by their mark; one that does not has none. */
    public static function knowsTests(): bool
    {
        return class_exists(TestMark::class);
    }

    private static function isTest(Request $request): bool
    {
        return self::knowsTests() && TestMark::isTest($request);
    }

    public static function isConsoleTrace(?string $traceId): bool
    {
        return stripos((string) $traceId, self::CONSOLE_TRACE) === 0;
    }

    /** The row for this call, or null when it is one of the anonymous calls that are left out. */
    private function describe(Request $request, $response, string $service, ?string $resource): ?array
    {
        $state = $request->attributes;
        $status = is_object($response) && method_exists($response, 'getStatusCode')
            ? (int) $response->getStatusCode()
            : (int) http_response_code();
        $body = $this->body($response);
        $message = $status >= 400 ? $this->message($body) : null;

        $outcome = CallOutcome::fromStatus($status);
        $refusal = null;
        if ($outcome !== CallOutcome::OK && $outcome !== CallOutcome::LIMITED) {
            if (!$state->get(self::ADMITTED)) {
                $refusal = Refusal::before($request, $status, $message);
            } elseif ($outcome === CallOutcome::REFUSED) {
                $refusal = Refusal::after($message);
            }
            $outcome = $refusal ? CallOutcome::REFUSED : $outcome;
        }
        $reason = $refusal ? ($state->get(self::REASON) ?? $refusal->reason) : null;

        $appId = Session::get('app.id') ?: $refusal?->appId;
        $userId = Session::getCurrentUserId();
        $appName = $refusal?->appName;
        if ($appName === null && $appId) {
            $appName = App::getCachedInfo($appId, 'name');
        }

        $traceId = TraceId::get();
        $console = self::isTest($request);
        // The pages of the admin interface are used by administrators; other calls with its key are real ones.
        $notInterface = !$console && $appName === self::CONSOLE_APP && !session('user.is_sys_admin');

        // RequestLogReport::isSampled() reads the same from the row.
        $known = $userId || ($appId && $reason !== Refusal::OLD_KEY);
        // A test from the admin interface does not stand for the calls of others.
        $kind = ($reason ?? $outcome) . $appId . ($console ? 'console' : '');
        if (!$known && !$this->takesAnonymous($request, $service, $kind)) {
            return null;
        }

        $agent = app()->bound('df.agent') ? app('df.agent') : null;
        $agentId = $agent?->id ?? Agent::idFromAppName($appName);
        $failed = $outcome === CallOutcome::FAILED;
        $table = QueryShape::table($resource);
        $notCovered = null;
        if ($reason === Refusal::NOT_ALLOWED) {
            // The access check looks at the path; behind it, only the answer says what was refused.
            $notCovered = Refusal::notCovered($message) ?? ($state->get(self::ADMITTED) ? null : [$service, $table]);
        }
        $now = hrtime(true);
        $started = $state->get(self::STARTED);
        $ended = $state->get(self::FINISHED) ?? $now;

        $none = PersonalFields::noneOf($request);
        $noRows = NoRows::of($request);

        return [
            'trace_id'        => $traceId,
            'agent_id'        => $agentId,
            'user_id'         => $userId,
            'role_id'         => Session::getRoleId() ?: $refusal?->roleId,
            'app_id'          => $appId ?: null,
            'service_name'    => Text::fit($service, 128),
            'resource'        => Text::fit(QueryShape::path($request, $resource), 512),
            'table_name'      => $table,
            'verb'            => mb_substr($request->method(), 0, 12),
            'status_code'     => $status,
            'row_count'       => $outcome === CallOutcome::OK ? $this->countRows($body) : null,
            'duration_ms'     => (int) round(($ended - $started) / 1_000_000),
            'occurred_at'     => now(),
            'outcome'         => $outcome,
            'reason'          => $reason,
            'error'           => $failed ? ErrorText::of($message, ErrorText::valuesOf($request, $resource)) : null,
            'query_shape'     => QueryShape::of(
                $request,
                $resource,
                !($failed && $message !== null && stripos($message, 'filter') !== false)
            ),
            'client_ip'       => config('df-agents.ledger.client_ip', true) ? Text::fit($request->ip(), 45) : null,
            'caller'          => Text::fit($this->callerName($appName, $agent?->name ?? null, $agentId), 80),
            'console'         => $console,
            'refused_service' => $notCovered[0] ?? null,
            'refused_table'   => $notCovered[1] ?? null,
            'started_ms'      => $state->get(self::STARTED_MS),
        ] + PersonalFields::columns($request)
            // Only on these: the columns are of later migrations, and no other call has to look whether they are there.
            + ($none !== null && self::knowsNoneFields() ? [self::NONE_FIELDS => $none] : [])
            + ($noRows !== null && self::knowsNoRows() ? [self::NO_ROWS => $noRows] : [])
            + ($request->headers->get(self::BY_TOOL_HEADER) === '1' && $request->headers->has(TraceId::HEADER) && self::knowsByTool()
                ? [self::BY_TOOL => true] : [])
            + ($notInterface && self::knowsNotInterface() ? [self::NOT_INTERFACE => true] : []);
    }

    private function write(array $row, bool $admitted): void
    {
        try {
            DB::table(self::TABLE)->insert($row);
        } catch (QueryException $e) {
            if (self::isExtended() && self::hasDetails()) {
                throw $e;
            }
            // Updated files, migration still to run: go on recording what the
            // table holds. Without an outcome that is only the calls that
            // reached a service.
            $present = array_flip(Schema::getColumnListing(self::TABLE));
            if (isset($present['outcome']) || ($admitted && $row['outcome'] !== CallOutcome::LIMITED)) {
                DB::table(self::TABLE)->insert(array_intersect_key($row, $present));
            }
        }
    }

    /**
     * Service and path below it. From the route, because the version in
     * /api/v2/{service}/... is optional and service names ignore case.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function target(Request $request): array
    {
        $service = $request->route('service');
        if (is_string($service) && $service !== '') {
            $resource = $request->route('resource');

            return [strtolower($service), is_string($resource) && $resource !== '' ? $resource : null];
        }

        // Routes other packages add to the group without these parameters.
        $prefix = trim(config('df.api_route_prefix', 'api'), '/') . '/v2/';
        $path = $request->decodedPath();
        if (!str_starts_with($path, $prefix)) {
            return [null, null];
        }
        $segments = explode('/', substr($path, strlen($prefix)), 2);

        return [strtolower($segments[0]) ?: null, ($segments[1] ?? '') ?: null];
    }

    /** The agent, else the key, else the person. Behind the admin interface's own key it is the person. */
    private function callerName(?string $appName, ?string $agentName, ?int $agentId): ?string
    {
        if ($agentName === null && $agentId) {
            $agentName = Agent::whereId($agentId)->value('name');
        }
        $person = Session::get('user.name') ?: Session::get('user.email');
        if ($person && $appName === self::CONSOLE_APP) {
            return $person;
        }

        return $agentName ?? $appName ?? $person;
    }

    private function takesAnonymous(Request $request, string $service, string $reason): bool
    {
        // The name in the path is free text; only services that exist count one by one.
        $bucket = [$this->network((string) $request->ip()), ServiceManager::getServiceIdByName($service) ? $service : '?', $reason];

        return Cache::add('df-agents:ledger:' . sha1(implode('|', $bucket)), 1, self::ANONYMOUS_SECONDS)
            && RateLimiter::hit('df-agents:ledger:anonymous', self::ANONYMOUS_SECONDS) <= self::ANONYMOUS_ROWS;
    }

    /** One IPv6 connection usually has a whole /64 of addresses to choose from. */
    private function network(string $ip): string
    {
        $packed = str_contains($ip, ':') ? @inet_pton($ip) : false;

        return is_string($packed) && strlen($packed) === 16 ? bin2hex(substr($packed, 0, 8)) : $ip;
    }

    /** The decoded response body, or null when it is not JSON or over 8 MB. */
    private function body($response): ?array
    {
        if (!is_object($response) || !method_exists($response, 'getContent')) {
            return null;
        }
        // Laravel keeps what the content was made from; most answers were an array.
        if (is_array($response->original ?? null)) {
            return $response->original;
        }
        $content = $response->getContent();
        if (!is_string($content) || $content === '' || strlen($content) > self::MAX_BODY_BYTES
            || !in_array($content[0], ['{', '['], true)
        ) {
            return null;
        }
        $body = json_decode($content, true);

        return is_array($body) ? $body : null;
    }

    /** Rows returned or affected: {"resource":[...]} => count, a single {"id":...} => 1, else null. */
    private function countRows(?array $body): ?int
    {
        return match (true) {
            is_array($body['resource'] ?? null) => count($body['resource']),
            isset($body['id'])                  => 1,
            default                             => null,
        };
    }

    /** The error message of an answer; for a batch also the message of the first record that failed. */
    private function message(?array $body): ?string
    {
        $error = $body['error'] ?? null;
        $message = is_array($error) ? ($error['message'] ?? null) : ($body['message'] ?? $error);
        if (!is_string($message)) {
            return null;
        }

        $first = is_array($error) ? ($error['context']['error'][0] ?? null) : null;
        $detail = is_int($first) ? ($error['context']['resource'][$first]['message'] ?? null) : null;

        return is_string($detail) ? rtrim($message) . ' ' . $detail : $message;
    }
}
