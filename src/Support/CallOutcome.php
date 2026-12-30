<?php

namespace DreamFactory\Core\Agents\Support;

/**
 * How a call ended, in one word (agent_activity_ledger.outcome). Rows written
 * before that column existed have none; theirs is read from the status code.
 */
final class CallOutcome
{
    public const OK = 'ok';
    /** 401, 403, or a 400 for a call without usable credentials. */
    public const REFUSED = 'refused';
    /** 429 */
    public const LIMITED = 'limited';
    /** any other 4xx, and 5xx */
    public const FAILED = 'failed';

    public const ALL = [self::OK, self::REFUSED, self::LIMITED, self::FAILED];

    /** The same mapping as fromStatus(), as conditions on status_code. */
    private const STATUS_SQL = [
        self::OK      => 'status_code < 400',
        self::REFUSED => 'status_code in (401, 403)',
        self::LIMITED => 'status_code = 429',
        self::FAILED  => '(status_code >= 400 and status_code not in (401, 403, 429))',
    ];

    public static function fromStatus(int $status): string
    {
        return match (true) {
            $status < 400                    => self::OK,
            in_array($status, [401, 403], true) => self::REFUSED,
            $status === 429                  => self::LIMITED,
            default                          => self::FAILED,
        };
    }

    /** Condition for one outcome that covers rows with and without the column filled. */
    public static function sql(string $outcome): string
    {
        if (!isset(self::STATUS_SQL[$outcome])) {
            throw new \InvalidArgumentException("Unknown outcome '$outcome'.");
        }

        return "(outcome = '$outcome' or (outcome is null and " . self::STATUS_SQL[$outcome] . '))';
    }
}
