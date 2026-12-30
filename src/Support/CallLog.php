<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Agents\Http\Middleware\ActivityLedger;
use DreamFactory\Core\Utility\LogContext;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Finds the lines of the application log that belong to one call.
 *
 * Every line of a call ends with its request number (df-core's LogContext) and the millisecond it began, which the
 * ledger has as well. The number alone may be that of many calls: a client can send its own and use it again.
 *
 *   [2026-12-29T10:44:09.135822+00:00] local.ERROR: Failed to ... {"code":500} {"request":"5f0c2f8e","started":1798541049100}
 */
final class CallLog
{
    /** Field of a log line with the start of the call, in milliseconds. */
    public const STARTED = 'started';

    /** What was found out about the lines of a call. */
    public const FOUND = 'found';
    /** The call wrote none. */
    public const NONE = 'none';
    /** No such call was recorded here; it may never have reached this server. */
    public const NOT_RECORDED = 'not_recorded';
    /** The call is from before its lines were marked, or this df-core does not mark them. */
    public const NOT_MARKED = 'not_marked';
    /** The log of that time is not there any more, or longer than what is looked through. */
    public const TOO_OLD = 'too_old';
    /** The log goes to another place than a file of this server. */
    public const ELSEWHERE = 'elsewhere';

    public const MAX_LINES = 50;

    /** Bytes of a file that are looked through, from its end. */
    private const MAX_BYTES = 33_554_432;

    /** Bytes of one entry that are kept, first and last. */
    private const MAX_ENTRY = 65_536;

    private const HEAD = '/^\[(\d{4}-\d\d-\d\d[ T][\d:.]+(?:Z|[+-]\d\d:?\d\d)?)\] [\w-]+\.([A-Z]+): ?/';

    private const ERRORS = ['EMERGENCY', 'ALERT', 'CRITICAL', 'ERROR'];

    /** Lines at level error or above that were written since the call began. */
    private static int $errors = 0;

    /** @param \Illuminate\Contracts\Events\Dispatcher $events */
    public static function follow($events): void
    {
        $events->listen(MessageLogged::class, static function (MessageLogged $line): void {
            if (in_array(strtoupper((string) $line->level), self::ERRORS, true)) {
                self::$errors++;
            }
        });
    }

    public static function begins(int $startedMs): void
    {
        self::$errors = 0;
        if (self::marks()) {
            LogContext::add(self::STARTED, $startedMs);
        }
    }

    /**
     * A call that failed on the server without a word in the log, or took long, gets its line. It says what the ledger
     * has, which is free of values.
     *
     * @param array $row of the ledger
     */
    public static function ended(array $row): void
    {
        $what = "{$row['verb']} {$row['service_name']}" . ($row['resource'] === null ? '' : "/{$row['resource']}");
        if ($row['status_code'] >= 500 && self::$errors === 0) {
            Log::error("$what failed with {$row['status_code']}" . (empty($row['error']) ? '.' : ": {$row['error']}"));
        }
        $slow = (int) config('df-agents.ledger.slow_ms', 5000);
        if ($slow > 0 && $row['duration_ms'] >= $slow) {
            Log::warning("$what took " . round($row['duration_ms'] / 1000, 1) . ' seconds.');
        }
    }

    private static function marks(): bool
    {
        return class_exists(LogContext::class);
    }

    /**
     * @param int|null $id of the call in the ledger, or null to look for a request number
     *
     * @return array{0: list<array>, 1: array} entries and meta
     */
    public static function of(?int $id, ?string $traceId): array
    {
        $calls = DB::table(ActivityLedger::TABLE)->orderByDesc('id')->limit(2)
            ->when($id !== null, fn ($query) => $query->where('id', $id), fn ($query) => $query->where('trace_id', $traceId))
            ->get();
        $row = $calls->first();
        // a number many calls have stands for all of them
        $one = $id !== null || $calls->count() === 1;
        $number = $row->trace_id ?? $traceId;
        $started = $one && $row ? ($row->started_ms ?? null) : null;
        $meta = [
            'id'         => $one && $row ? (int) $row->id : null,
            'trace_id'   => $number,
            'recorded'   => $row !== null,
            'state'      => self::NOT_RECORDED,
            'first_error' => null,
            'more'       => false,
            'file'       => null,
        ];
        if ($number === null) {
            return [[], $meta];
        }
        if (!self::marks() || ($one && $row && $started === null)) {
            return [[], ['state' => self::NOT_MARKED] + $meta];
        }

        $day = $row ? Carbon::parse($row->occurred_at) : now();
        $file = self::file($day);
        if ($file === null) {
            return [[], ['state' => self::ELSEWHERE] + $meta];
        }
        $meta['file'] = basename($file);
        $there = is_file($file);
        [$lines, $from] = $there ? self::linesOf($file, (string) $number, $started === null ? null : (int) $started) : [[], null];
        $entries = array_slice($lines, 0, self::MAX_LINES);
        $first = array_search(true, array_map(fn (array $line) => in_array(strtoupper($line['level']), self::ERRORS, true), $entries), true);

        return [$entries, [
            'state' => match (true) {
                $lines !== [] => self::FOUND,
                $row === null => self::NOT_RECORDED,
                !$there && !$day->isToday(), $from !== null && $from > $day->getTimestamp() => self::TOO_OLD,
                default => self::NONE,
            },
            'first_error' => $first === false ? null : $first,
            'more'        => count($lines) > self::MAX_LINES,
        ] + $meta];
    }

    /** The file the log of that day is in, or null when it goes somewhere else. */
    private static function file(Carbon $day): ?string
    {
        $names = [(string) config('logging.default', 'stack')];
        for ($i = 0; $i < 10 && $names; $i++) {
            $channel = (array) config('logging.channels.' . array_shift($names));
            $path = $channel['path'] ?? null;
            switch ($channel['driver'] ?? null) {
                case 'stack':
                    $names = [...array_filter((array) ($channel['channels'] ?? []), is_string(...)), ...$names];
                    break;
                case 'single':
                    return $path;
                case 'daily':
                    $parts = pathinfo((string) $path);

                    return ($parts['dirname'] ?? '.') . "/{$parts['filename']}-" . $day->copy()->setTimezone(config('app.timezone', 'UTC'))->format('Y-m-d')
                        . (isset($parts['extension']) ? ".{$parts['extension']}" : '');
            }
        }

        return null;
    }

    /**
     * @return array{0: list<array{at: string, level: string, message: ?string}>, 1: ?int} the entries, oldest first, and
     *         for a file that is too long to be read as a whole when the first entry that was read was written
     */
    private static function linesOf(string $file, string $number, ?int $started): array
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return [[], null];
        }
        $marks = ['"' . LogContext::REQUEST . '":' . json_encode($number)];
        if ($started !== null) {
            $marks[] = '"' . self::STARTED . "\":$started";
        }
        $lines = [];
        $from = null;
        $whole = true;
        $entry = null;
        $end = function () use (&$entry, &$lines, $marks): void {
            if ($entry === null || count($lines) > self::MAX_LINES) {
                return;
            }
            // the marks are at the very end; what a message quotes comes before
            $tail = substr($entry['text'], (int) strrpos($entry['text'], ' {'));
            foreach ($marks as $mark) {
                if (!preg_match('/' . preg_quote($mark, '/') . '[,}]/', $tail)) {
                    return;
                }
            }
            $lines[] = [
                'at'      => Carbon::parse($entry['at'])->utc()->format('Y-m-d H:i:s'),
                'level'   => strtolower($entry['level']),
                'message' => ErrorText::of(self::message($entry['text'])),
            ];
        };
        try {
            $size = (int) (fstat($handle)['size'] ?? 0);
            if ($size > self::MAX_BYTES) {
                fseek($handle, -self::MAX_BYTES, SEEK_END);
                fgets($handle); // the rest of a line
                $whole = false;
            }
            while (($line = fgets($handle)) !== false) {
                if (preg_match(self::HEAD, substr($line, 0, 100), $head)) {
                    $end();
                    $from ??= $whole ? null : Carbon::parse($head[1])->getTimestamp();
                    $entry = ['at' => $head[1], 'level' => $head[2], 'text' => substr($line, strlen($head[0]))];
                } elseif ($entry !== null) {
                    $entry['text'] .= $line;
                }
                if ($entry !== null && strlen($entry['text']) > 2 * self::MAX_ENTRY) {
                    $entry['text'] = substr($entry['text'], 0, self::MAX_ENTRY) . "\n" . substr($entry['text'], -self::MAX_ENTRY);
                }
            }
            $end();
        } finally {
            fclose($handle);
        }

        return [$lines, $from];
    }

    /** Without the context, which is JSON after the message. */
    private static function message(string $text): string
    {
        $at = strpos($text, ' {"');

        return rtrim($at === false ? $text : substr($text, 0, $at));
    }
}
