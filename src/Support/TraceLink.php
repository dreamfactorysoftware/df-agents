<?php

namespace DreamFactory\Core\Agents\Support;

/**
 * Finds the MCP tool call behind a data call, through the trace id both were
 * logged with (mcp_request_log.request_id and agent_activity_ledger.trace_id).
 *
 * Databases differ in how they compare the two: some ignore case, and request_id
 * is a char column, which some fill up with spaces. Here two ids are the same
 * when they differ in nothing else.
 */
final class TraceLink
{
    /** Start and duration are rounded, each on its own. */
    private const ROUNDING_MS = 2;

    /** @var array<string, object[]> tool calls by trace id, oldest first */
    private array $toolCalls = [];

    /** @param iterable<object{request_id: ?string, created_at: string, started_ms?: ?int, duration_ms?: ?int}> $toolCalls oldest first */
    public function __construct(iterable $toolCalls)
    {
        foreach ($toolCalls as $toolCall) {
            if (($key = self::key($toolCall->request_id)) !== null) {
                $this->toolCalls[$key][] = $toolCall;
            }
        }
    }

    /**
     * Usually a trace id belongs to one tool call. An AI chat has one for all
     * tool calls of a turn, and clients may send their own for several. Then a
     * data call belongs to the tool call it started in. Where the start of
     * either is not known, it belongs to the first one logged after it: a tool
     * call is logged when it ends.
     *
     * @param string   $time      when the data call was logged
     * @param int|null $startedMs when it started, in milliseconds
     */
    public function toolCall(?string $traceId, string $time, ?int $startedMs = null): ?object
    {
        $toolCalls = $this->toolCalls[self::key($traceId) ?? ''] ?? [];
        if ($startedMs !== null && count($toolCalls) > 1) {
            $around = null;
            foreach ($toolCalls as $toolCall) {
                $start = $toolCall->started_ms ?? null;
                // Of several at a time, the one that started last before the data call.
                if ($start !== null && $start <= $startedMs + self::ROUNDING_MS
                    && $startedMs <= $start + (int) $toolCall->duration_ms + self::ROUNDING_MS
                    && ($around === null || $start >= $around->started_ms)
                ) {
                    $around = $toolCall;
                }
            }
            if ($around !== null) {
                return $around;
            }
        }
        foreach ($toolCalls as $toolCall) {
            if ($toolCall->created_at >= $time) {
                return $toolCall;
            }
        }

        return $toolCalls ? end($toolCalls) : null;
    }

    /** A trace id as it was sent, null when there is none. */
    public static function id(?string $traceId): ?string
    {
        return rtrim((string) $traceId, ' ') ?: null;
    }

    private static function key(?string $traceId): ?string
    {
        $id = self::id($traceId);

        return $id === null ? null : strtolower($id);
    }
}
