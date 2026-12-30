<?php

namespace DreamFactory\Core\Agents\Support;

/**
 * The shape of a filter: its fields and operators, with every value as "?".
 *
 *   (member_id = 4711) AND (status IN ('open','late'))  ->  member_id = ?, status in ?
 *   state = 'CA' or state = 'TX'                        ->  state = ? or state = ?
 *
 * Reads the syntax DreamFactory's filter parsers accept (DbComparisonOperators,
 * DbLogicalOperators). Only field names and the operator words listed here are
 * ever copied; a filter this class cannot split with certainty gives "?".
 */
final class FilterShape
{
    public const UNREADABLE = '?';

    /** A field name, also "table.field". */
    public const NAME = '[\p{L}_][\p{L}\p{N}_$-]*(?:\.[\p{L}_][\p{L}\p{N}_$-]*)*';

    private const MAX_BYTES = 8000;
    private const MAX_DEPTH = 20;
    private const MAX_NAME = 64;

    private const COMPARISON = '/\G(?:(?<symbol>>=|<=|!=|<>|=|>|<)|(?<word>IS\s+NOT\s+NULL|IS\s+NULL|(?:NOT\s+)?'
        . '(?:IN|LIKE|CONTAINS|STARTS\s+WITH|ENDS\s+WITH|BETWEEN)|GTE|LTE|NE|EQ|GT|LT|ALL)(?=[\s(\'"]|\)|$))/iu';
    private const LOGICAL = '/\G(?:(AND|OR|NOR|XOR)(?=[\s(])|(&&|\|\|))/i';

    private int $at = 0;

    private function __construct(private readonly string $filter)
    {
    }

    public static function of(mixed $filter): string
    {
        if (!is_string($filter) || trim($filter) === '' || strlen($filter) > self::MAX_BYTES
            || !mb_check_encoding($filter, 'UTF-8')
            // Databases disagree on whether a backslash escapes a quote, so where a value ends is open.
            || str_contains($filter, '\\')
        ) {
            return self::UNREADABLE;
        }

        $reader = new self($filter);
        $shape = $reader->conditions(0);
        $reader->space();

        return ($shape === null || $reader->at < strlen($filter)) ? self::UNREADABLE : $shape['text'];
    }

    /**
     * One or more conditions joined by logical operators.
     *
     * @return array{text: string, joined: ?string}|null null when it cannot be read
     */
    private function conditions(int $depth): ?array
    {
        if ($depth > self::MAX_DEPTH || ($first = $this->condition($depth)) === null) {
            return null;
        }

        // "and" binds tighter than the others: gather runs of it first.
        $runs = [[$first]];
        $joins = [];
        while (($operator = $this->logical()) !== null) {
            if (($next = $this->condition($depth)) === null) {
                return null;
            }
            if ($operator === 'and') {
                $runs[array_key_last($runs)][] = $next;
            } else {
                $joins[] = $operator;
                $runs[] = [$next];
            }
        }

        $shape = self::join($runs[0], 'and');
        foreach ($joins as $i => $operator) {
            $shape = self::join([$shape, self::join($runs[$i + 1], 'and')], $operator);
        }

        return $shape;
    }

    /** @return array{text: string, joined: ?string}|null */
    private function condition(int $depth): ?array
    {
        $this->space();
        if ($this->take('/\GNOT(?=[\s(])/i') !== null) {
            $inner = $this->condition($depth + 1);

            return $inner === null ? null : ['text' => 'not ' . self::wrapped($inner), 'joined' => null];
        }
        if ($this->take('/\G\(/') !== null) {
            $inner = $this->conditions($depth + 1);
            $this->space();

            return ($inner === null || $this->take('/\G\)/') === null) ? null : $inner;
        }

        $name = $this->take('/\G' . self::NAME . '/u');
        if ($name === null || mb_strlen($name) > self::MAX_NAME) {
            return null;
        }
        $this->space();
        if (!preg_match(self::COMPARISON, $this->filter, $m, PREG_UNMATCHED_AS_NULL, $this->at)) {
            return null;
        }
        $this->at += strlen($m[0]);
        $operator = $m['symbol'] ?? strtolower(preg_replace('/\s+/', ' ', $m['word']));

        $read = match (true) {
            str_ends_with($operator, 'null')    => true,
            str_ends_with($operator, 'between') => $this->bound() && $this->logical() === 'and' && $this->bound(),
            in_array($operator, ['in', 'not in', 'all'], true) => $this->valueList(),
            default                             => $this->value(),
        };
        if (!$read) {
            return null;
        }
        $values = match (true) {
            str_ends_with($operator, 'null')    => '',
            str_ends_with($operator, 'between') => ' ? and ?',
            default                             => ' ?',
        };

        return ['text' => $name . ' ' . $operator . $values, 'joined' => null];
    }

    private function logical(): ?string
    {
        $this->space();
        $operator = $this->take(self::LOGICAL);

        return match ($operator) {
            null    => null,
            '&&'    => 'and',
            '||'    => 'or',
            default => strtolower($operator),
        };
    }

    /** A quoted value, or everything up to the next logical operator or closing parenthesis. */
    private function value(): bool
    {
        $this->space();
        if ($this->quoteAhead()) {
            return $this->quoted();
        }

        $start = $this->at;
        $open = 0;
        for ($length = strlen($this->filter); $this->at < $length; $this->at++) {
            $c = $this->filter[$this->at];
            if ($c === "'" || $c === '"') {
                return false;
            }
            if ($c === '(') {
                $open++;
            } elseif ($c === ')') {
                if ($open === 0) {
                    break;
                }
                $open--;
            } elseif ($open === 0 && $this->at > $start
                && (ctype_space($this->filter[$this->at - 1]) || $c === '&' || $c === '|')
                && preg_match(self::LOGICAL, $this->filter, $m, 0, $this->at)
            ) {
                break;
            }
        }

        return $open === 0 && trim(substr($this->filter, $start, $this->at - $start)) !== '';
    }

    /** One end of a BETWEEN. */
    private function bound(): bool
    {
        $this->space();

        return $this->quoteAhead() ? $this->quoted() : $this->take('/\G[^\s()\'"]+/') !== null;
    }

    private function valueList(): bool
    {
        $this->space();
        if ($this->take('/\G\(/') === null) {
            return false;
        }
        do {
            $this->space();
            if ($this->quoteAhead()) {
                if (!$this->quoted()) {
                    return false;
                }
            } else {
                $this->take('/\G[^,()\'"]+/');
            }
            $this->space();
        } while ($this->take('/\G,/') !== null);

        return $this->take('/\G\)/') !== null;
    }

    private function quoteAhead(): bool
    {
        return in_array($this->filter[$this->at] ?? '', ["'", '"'], true);
    }

    /** A quoted value; a doubled quote stands for one. What follows must not be part of the value. */
    private function quoted(): bool
    {
        $quote = $this->filter[$this->at];

        return $this->take('/\G' . $quote . '(?:[^' . $quote . ']|' . $quote . $quote . ')*+' . $quote . '(?=[\s),]|&&|\|\||$)/') !== null;
    }

    private function space(): void
    {
        $this->at += strspn($this->filter, " \t\r\n", $this->at);
    }

    private function take(string $pattern): ?string
    {
        if (preg_match($pattern, $this->filter, $m, 0, $this->at) !== 1) {
            return null;
        }
        $this->at += strlen($m[0]);

        return $m[0];
    }

    /** @param array<array{text: string, joined: ?string}> $shapes */
    private static function join(array $shapes, string $operator): array
    {
        if (count($shapes) === 1) {
            return $shapes[0];
        }
        $texts = array_map(
            fn (array $shape) => $shape['joined'] === $operator ? $shape['text'] : self::wrapped($shape),
            $shapes
        );

        return ['text' => implode($operator === 'and' ? ', ' : " $operator ", $texts), 'joined' => $operator];
    }

    private static function wrapped(array $shape): string
    {
        return $shape['joined'] === null ? $shape['text'] : '(' . $shape['text'] . ')';
    }
}
