<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Enums\ApiOptions;
use Illuminate\Http\Request;

/**
 * An error message as the ledger keeps it: what went wrong, without the data it
 * went wrong with.
 *
 *   SQLSTATE[23000]: 1062 Duplicate entry 'a@b.c' for key 'email' (Connection: ...
 *   ->  SQLSTATE[…]: … Duplicate entry … for key …
 */
final class ErrorText
{
    public const MAX_LENGTH = 300;

    /** Statement, connection and row details that drivers append to a message. */
    private const DETAILS = '/\s*\((?:SQL|Connection)\b|\s*\b(?:DETAIL|CONTEXT|STATEMENT|QUERY|LINE \d+)\s*:'
        . '|\s*The duplicate key value is\b/';

    /** Options whose values are names, directions or page sizes. */
    private const NAME_OPTIONS = [
        ApiOptions::FIELDS, ApiOptions::ORDER, ApiOptions::GROUP, ApiOptions::RELATED, ApiOptions::ID_FIELD,
        ApiOptions::ID_TYPE, ApiOptions::LIMIT, ApiOptions::OFFSET,
    ];

    /** Arguments of MCP tools whose values are names. */
    private const NAME_ARGUMENTS = ['table_name', 'fields', 'related', 'group_by', 'service', 'service_name'];

    /** Request values that are looked for in the message. */
    private const MAX_VALUES = 20000;

    /**
     * @param string[] $values request values that must not appear in the text
     */
    public static function of(?string $message, array $values = []): ?string
    {
        if ($message === null || trim($message) === '') {
            return null;
        }

        // API errors carry the message HTML-encoded.
        $text = html_entity_decode(mb_scrub($message, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = self::withoutEnvelope($text);
        $text = mb_substr(preg_split(self::DETAILS, $text, 2)[0], 0, 2000);

        foreach ($values as $value) {
            if (mb_stripos($text, $value) === false) {
                continue;
            }
            $text = preg_replace(
                '/(?<![\p{L}\p{N}])' . preg_quote($value, '/') . '(?![\p{L}\p{N}])/iu',
                Text::GAP,
                $text
            ) ?? $text;
        }

        $text = self::withoutQuoted($text);
        $text = preg_replace('/=\s*\([^()]*\)/', '=(' . Text::GAP . ')', $text);
        $text = preg_replace('/[^\s@<>()]+@[^\s@<>()]+/', Text::GAP, $text);
        // Four or more digits: codes, dates and addresses first, then numbers written in groups.
        $long = fn (array $m) => preg_match_all('/\p{Nd}/u', $m[0]) >= 4 ? Text::GAP : $m[0];
        $text = preg_replace_callback('/[\p{L}\p{N}_-]*\p{Nd}[\p{L}\p{N}_:\/.,-]*(?<![:.,])/u', $long, $text);
        $text = preg_replace_callback('/\+?\d[\d ()+.-]*\d/', $long, $text);
        $text = preg_replace('/(?:' . Text::GAP . '[\s,]*){2,}(?=\s|$)/u', Text::GAP, $text);

        return Text::fit(preg_replace('/\s+/u', ' ', $text), self::MAX_LENGTH);
    }

    /** An answer of this server inside a message, as MCP tools pass it on, becomes the message it holds. */
    private static function withoutEnvelope(string $text): string
    {
        $from = strpos($text, '{"error":');
        if ($from === false) {
            return $text;
        }
        $to = strrpos($text, '}');
        $body = json_decode(substr($text, $from, $to === false ? null : $to - $from + 1), true);
        $message = $body['error']['message'] ?? null;

        return is_string($message) ? substr($text, 0, $from) . $message . substr($text, $to + 1) : $text;
    }

    /**
     * The values a request carried: in its parameters, its path and its body.
     * Names (the part of a filter before an operator, the keys of a record) are
     * not values.
     *
     * @return string[] longest first
     */
    public static function valuesOf(Request $request, ?string $resource): array
    {
        $values = [];
        $add = function (mixed $value) use (&$values): void {
            if ((is_string($value) || is_int($value) || is_float($value)) && count($values) < self::MAX_VALUES) {
                $value = trim((string) $value);
                // One character is no use as a search term: it would match everywhere.
                if (mb_strlen($value) > 1 && mb_strlen($value) <= 2000 && mb_check_encoding($value, 'UTF-8')) {
                    $values[mb_strtolower($value)] = true;
                }
            }
        };
        $read = function (array $options) use ($add): void {
            foreach ($options as $name => $value) {
                if (is_array($value)) {
                    array_walk_recursive($value, $add);
                } elseif (in_array($name, [ApiOptions::FILTER, ApiOptions::HAVING, 'where'], true)) {
                    array_map($add, self::filterValues((string) $value));
                } elseif (!in_array($name, self::NAME_OPTIONS, true)) {
                    $add($value);
                    array_map($add, preg_split('/["\',:{}\[\]]+/', (string) $value));
                }
            }
        };

        $read($request->query->all());
        // _table/{table}/{id}, _proc/{name}({arguments}), {anything}/{else}
        if ($resource !== null && preg_match('#^(?:_\w+/[^/(]+|[^_/][^/]*)[/(](.+?)\)?$#s', $resource, $m)) {
            $add($m[1]);
            array_map($add, preg_split('/[,\/]/', $m[1]));
        }
        $body = QueryShape::body($request);
        if ($body !== null) {
            $read($body);
        } else {
            $read($request->request->all());
            // XML and CSV: the text between tags and separators
            array_map($add, preg_split('/<[^>]*>|[,;"\t\r\n]+/', substr($request->getContent(), 0, 1_000_000)));
        }

        return self::longestFirst($values);
    }

    /**
     * The values in the arguments of an MCP tool, and the argument names that
     * are none. What names a table or a field is not a value.
     *
     * @return string[] longest first
     */
    public static function valuesIn(array $arguments): array
    {
        $values = [];
        $add = function (mixed $value) use (&$add, &$values): void {
            if (count($values) >= self::MAX_VALUES) {
                return;
            }
            if (is_array($value)) {
                foreach ($value as $name => $inner) {
                    if (in_array($name, self::NAME_ARGUMENTS, true) && is_string($inner)
                        && !in_array(false, array_map(QueryShape::isName(...), array_map('trim', explode(',', $inner))), true)
                    ) {
                        continue;
                    }
                    if (is_string($name) && !QueryShape::isName($name)) {
                        $add($name);
                    }
                    $add($inner);
                }
            } elseif (is_string($value) || is_int($value) || is_float($value)) {
                $value = trim((string) $value);
                if (mb_strlen($value) > 1 && mb_strlen($value) <= 2000) {
                    $values[mb_strtolower($value)] = true;
                    foreach (self::filterValues($value) as $part) {
                        if (mb_strlen(trim($part)) > 1) {
                            $values[mb_strtolower(trim($part))] = true;
                        }
                    }
                }
            }
        };
        $add($arguments);

        return self::longestFirst($values);
    }

    /** @param array<string, true> $values */
    private static function longestFirst(array $values): array
    {
        $values = array_map('strval', array_keys($values));
        usort($values, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $values;
    }

    /** Quoted text and the words to the right of an operator. */
    private static function filterValues(string $filter): array
    {
        $values = [];
        preg_match_all('/\'((?:[^\']|\'\')*)\'|"((?:[^"]|"")*)"/', $filter, $quoted, PREG_SET_ORDER);
        foreach ($quoted as $m) {
            $values[] = $m[2] ?? $m[1];
        }
        $bare = preg_replace('/\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"/', ' ', $filter);
        foreach (preg_split('/[\s(),]+(?:and|or|nor|xor|not|&&|\|\|)[\s(]+/i', $bare) as $condition) {
            // Without the field name in front, and without the operator words.
            $right = preg_replace('/^[\s(]*' . FilterShape::NAME . '/u', '', $condition) ?? $condition;
            foreach (preg_split('/[\s(),=<>!]+/', $right) as $word) {
                if (!preg_match('/^(?:not|in|like|is|null|contains|starts|ends|with|between|and|or|all|n?eq?|[gl]te?)$/i', $word)) {
                    $values[] = $word;
                }
            }
        }

        return $values;
    }

    /**
     * Everything between quotes, the quotes included. An apostrophe inside a
     * word (doesn't) is not a quote. When quotes are left over, it is open which
     * of them belong together: then the text from the first to the last goes.
     */
    private static function withoutQuoted(string $text): string
    {
        $closed = preg_replace(
            [
                '/(?<![\p{L}\p{N}])\'.*?\'(?![\p{L}\p{N}])/su',
                '/"[^"]*"/su',
                '/`[^`]*`/su',
                '/[\x{2018}\x{201C}\x{00AB}].*?[\x{2019}\x{201D}\x{00BB}](?![\p{L}\p{N}])/su',
            ],
            Text::GAP,
            $text
        ) ?? Text::GAP;

        $stray = '(?:["`]|(?<![\p{L}\p{N}])\'|\'(?![\p{L}\p{N}]))';
        if (!preg_match('/' . $stray . '/u', $closed)) {
            return $closed;
        }

        return preg_match('/^(.*?)["`\']/su', $text, $m) ? $m[1] . Text::GAP : $closed;
    }
}
