<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Adds to each MCP tool call in mcp_request_log what that log does not hold:
 * the names of the arguments, what was asked for without any value, the message of a call that failed, the name the
 * client gave itself, its address, and the start in milliseconds.
 *
 * An MCP server makes the data calls of a tool from this machine, so to the
 * ledger they all come from here. They get the address of the client instead:
 * whichever of the two rows is written last sees to it.
 *
 * Follows the rows df-mcp-server writes. All work waits until the answer has
 * been sent, so no client waits for it, and a failure stays here.
 */
final class ToolCallNotes
{
    public const TABLE = 'agent_tool_call';

    /** Column of a later migration. */
    public const ASKED = 'asked';

    private const LOGGED = 'eloquent.created: DreamFactory\Core\McpServer\Models\McpRequestLog';

    /** Request attribute with the row in mcp_request_log. */
    private const ROW = 'df.tool_call.row';

    private const MAX_ANSWER_BYTES = 1_000_000;

    /** Span of ids covered by one DELETE. */
    private const PRUNE_STEP = 5000;

    /** A client says its name when it connects; it is kept while it goes on calling. */
    private const CLIENT_SECONDS = 86400;

    public static function knowsAsked(): bool
    {
        return Schema::hasColumn(self::TABLE, self::ASKED);
    }

    public static function follow(Dispatcher $events): void
    {
        $events->listen(self::LOGGED, function ($row): void {
            if (in_array($row->method, ['tools/call', 'initialize'], true)) {
                request()->attributes->set(self::ROW, (object) [
                    'id'         => $row->id,
                    'method'     => $row->method,
                    'status'     => $row->status,
                    // Behind OAuth the log has the name the client registered with.
                    'registered' => $row->client_id !== null,
                    'caller'     => [$row->service_id, $row->app_id, $row->user_id],
                    'trace_id'   => $row->request_id,
                    'started_ms' => ($now = (int) round(microtime(true) * 1000)) - (int) $row->duration_ms,
                    'ended_ms'   => $now,
                ]);
            }
        });
        $events->listen(RequestHandled::class, function (RequestHandled $handled): void {
            $row = $handled->request->attributes->get(self::ROW);
            if ($row !== null) {
                $handled->request->attributes->remove(self::ROW);
                app()->terminating(fn () => self::write($row, $handled->request, $handled->response));
            }
        });
    }

    /** @param object $row see follow() */
    private static function write(object $row, Request $request, $response): void
    {
        // The application calls this again for the next request where it lives on.
        if ($row->id === null) {
            return;
        }
        $id = (int) $row->id;
        $row->id = null;

        try {
            $params = QueryShape::body($request)['params'] ?? null;
            $params = is_array($params) ? $params : [];
            $client = $row->registered ? null : self::client($row, $request, $params);
            if ($row->method !== 'tools/call') {
                return;
            }

            $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            $address = config('df-agents.ledger.client_ip', true) ? Text::fit($request->ip(), 45) : null;
            $message = $row->status === 'success' ? null : self::message($response);
            // Emptied, a table may give out the same ids again: then this is about the new call.
            DB::table(self::TABLE)->updateOrInsert(['tool_call_id' => $id], [
                'arguments'    => implode(',', self::argumentNames($arguments)),
                'error'        => ErrorText::of($message, ErrorText::valuesIn($arguments)),
                'client'       => $client,
                'client_ip'    => $address,
                'started_ms'   => $row->started_ms,
                'created_at'   => Carbon::now(),
            ] + (self::knowsAsked() ? [
                // As in the ledger: the names in a filter nobody could read are not known to be names.
                self::ASKED => QueryShape::ofArguments($arguments, $message === null || stripos($message, 'filter') === false),
            ] : []));
            if ($address !== null && !self::isThisMachine($request, $address) && ActivityLedger::hasDetails()) {
                DB::table(ActivityLedger::TABLE)
                    ->where('trace_id', $row->trace_id)
                    ->whereBetween('started_ms', [$row->started_ms - 2, $row->ended_ms + 2])
                    ->whereIn('client_ip', self::ownAddresses($request))
                    ->update(['client_ip' => $address]);
            }
        } catch (\Throwable $e) {
            try {
                // Updated files, migration still to run: nothing to write to yet.
                if (Schema::hasTable(self::TABLE)) {
                    Log::warning('agent_tool_call write failed: ' . $e->getMessage());
                }
            } catch (\Throwable) {
            }
        }
    }

    /** For a data call that was just written: see above. */
    public static function dataCallWritten(Request $request, array $row): void
    {
        // Only an MCP server, or another program on this machine, sends a trace id from here.
        if (!$request->headers->has(TraceId::HEADER) || !self::isThisMachine($request, (string) $row['client_ip'])
            || !Schema::hasTable(self::TABLE) || !Schema::hasTable('mcp_request_log')
        ) {
            return;
        }

        $address = DB::table('mcp_request_log as m')->join(self::TABLE . ' as n', 'n.tool_call_id', '=', 'm.id')
            ->where('m.request_id', $row['trace_id'])->where('n.started_ms', '<=', $row['started_ms'] + 2)
            ->orderByDesc('m.id')->first(['n.client_ip', 'n.started_ms', 'm.duration_ms']);
        if ($address?->client_ip !== null
            && $row['started_ms'] <= $address->started_ms + $address->duration_ms + 2
        ) {
            DB::table(ActivityLedger::TABLE)
                ->where('trace_id', $row['trace_id'])->where('started_ms', $row['started_ms'])
                ->whereIn('client_ip', self::ownAddresses($request))
                ->update(['client_ip' => $address->client_ip]);
        }
    }

    private static function isThisMachine(Request $request, string $address): bool
    {
        return in_array($address, self::ownAddresses($request), true);
    }

    /** @return string[] */
    private static function ownAddresses(Request $request): array
    {
        return array_values(array_filter(['127.0.0.1', '::1', $request->server('SERVER_ADDR')]));
    }

    public static function prune(\DateTimeInterface $before): int
    {
        if (!Schema::hasTable(self::TABLE)) {
            return 0;
        }

        // In steps by id, like the ledger (see Commands\PruneLedger).
        $deleted = 0;
        $expired = DB::table(self::TABLE)->where('created_at', '<', $before);
        $last = (clone $expired)->max('tool_call_id');
        for ($from = (clone $expired)->min('tool_call_id'); $from !== null && $from <= $last; $from += self::PRUNE_STEP) {
            $deleted += (clone $expired)->where('tool_call_id', '>=', $from)
                ->where('tool_call_id', '<', $from + self::PRUNE_STEP)->delete();
        }

        return $deleted;
    }

    /** @return string[] what is not a name is shown as "?" */
    private static function argumentNames(array $arguments): array
    {
        $names = [];
        $length = 0;
        foreach (array_keys($arguments) as $name) {
            $name = QueryShape::isName((string) $name) ? (string) $name : '?';
            $length += mb_strlen($name) + 1;
            if ($length > 290) {
                $names[] = Text::GAP;
                break;
            }
            $names[] = $name;
        }

        return $names;
    }

    /**
     * The name the client gave itself: with this call, or when it connected.
     * Clients connect without a session here, so a call is put down to the
     * client that connected with the same key from the same address and
     * program; to none when several did.
     */
    private static function client(object $row, Request $request, array $params): ?string
    {
        $key = 'df-agents:mcp-client:' . sha1(json_encode(
            [...$row->caller, $request->ip(), (string) $request->userAgent()],
            JSON_INVALID_UTF8_SUBSTITUTE
        ));
        $known = Cache::get($key);

        $said = ($row->method === 'initialize' ? $params['clientInfo'] ?? null : null)
            ?? $params['_meta']['io.modelcontextprotocol/clientInfo'] ?? null;
        $said = is_array($said) && is_string($said['name'] ?? null) ? Text::fit($said['name'], 80) : null;
        if ($row->method === 'initialize' && $said !== null) {
            $known = $known === null || $known === $said ? $said : '';
        }
        if ($known !== null) {
            Cache::put($key, $known, self::CLIENT_SECONDS);
        }

        return $said ?? ($known ?: null);
    }

    /** The text of a failed answer: a tool result marked as an error, or a JSON-RPC error. */
    private static function message($response): ?string
    {
        $content = is_object($response) && method_exists($response, 'getContent') ? $response->getContent() : null;
        if (!is_string($content) || $content === '' || strlen($content) > self::MAX_ANSWER_BYTES) {
            return null;
        }
        // Sent as an event stream, the last message is the answer.
        if ($content[0] !== '{' && preg_match_all('/^data:\s*(\{.*)$/m', $content, $m)) {
            $content = end($m[1]);
        }
        $body = json_decode($content, true);
        $text = $body['result']['content'][0]['text'] ?? $body['error']['message'] ?? $body['error'] ?? null;

        return is_string($text) ? $text : null;
    }
}
