<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Enums\ApiOptions;
use Illuminate\Http\Request;

/**
 * What a table call asked for and how, without any value it carried:
 *
 *   fields=claim_id,amount; filter=member_id = ?, status in ?; order=amount desc; limit=50
 *   records=3
 *
 * Only the options listed here are read, and only names, directions and page
 * sizes are copied. Other services use the same parameter names for their own
 * purposes (order=<an order number>), so calls outside _table/ have no shape.
 */
final class QueryShape
{
    public const MAX_LENGTH = 300;

    /** Room for the field list, so that the filter after it still fits. */
    private const MAX_NAMES = 120;
    private const MAX_BODY_BYTES = 8_000_000;

    /**
     * @param string|null $resource   path below the service, e.g. _table/members
     * @param bool        $filterRead false when the service could not read the
     *                                filter: its field names are then unconfirmed
     */
    public static function of(Request $request, ?string $resource, bool $filterRead = true): ?string
    {
        if ($resource === null || !preg_match('#^_table/[^/]#', $resource)) {
            return null;
        }

        $query = $request->query->all();
        $options = $query + self::bodyOptions($request);
        $parts = self::ofOptions($options, $filterRead);
        array_push($parts, ...self::ofRelated($query));
        if (filter_var(ApiOptions::checkArray(ApiOptions::COUNT_ONLY, $options), FILTER_VALIDATE_BOOLEAN)) {
            $parts[] = ApiOptions::COUNT_ONLY . '=true';
        }
        if (($records = self::records($request, $query)) !== null) {
            $parts[] = 'records=' . $records;
        }

        return Text::fit(implode('; ', $parts), self::MAX_LENGTH);
    }

    /**
     * The same of the arguments of an MCP tool, which names its options as a table call does: without a table there
     * is nothing to say. Lists come as text or as an array.
     */
    public static function ofArguments(array $arguments, bool $filterRead = true): ?string
    {
        if (!is_string($arguments['table_name'] ?? null)) {
            return null;
        }
        $text = fn (mixed $value) => match (true) {
            is_int($value) => (string) $value,
            is_array($value) && array_is_list($value) && $value === array_filter($value, is_string(...)) => implode(',', $value),
            default => $value,
        };
        $ids = $arguments['ids'] ?? null;
        $records = is_array($arguments['records'] ?? null) ? count($arguments['records']) : match (true) {
            is_array($ids)                => count($ids),
            is_string($ids) && $ids !== '' => count(explode(',', $ids)),
            is_int($ids)                  => 1,
            default                       => null,
        };
        $parts = self::ofOptions(array_map($text, $arguments), $filterRead);
        if ($records !== null) {
            $parts[] = 'records=' . $records;
        }

        return Text::fit(implode('; ', $parts), self::MAX_LENGTH);
    }

    /** @return list<string> */
    private static function ofOptions(array $options, bool $filterRead): array
    {
        $filter = fn ($value) => $filterRead ? FilterShape::of($value) : FilterShape::UNREADABLE;
        $readers = [
            ApiOptions::FIELDS   => fn ($value) => self::names($value, true),
            ApiOptions::FILTER   => $filter,
            ApiOptions::GROUP    => fn ($value) => self::names($value),
            ApiOptions::HAVING   => $filter,
            ApiOptions::ORDER    => fn ($value) => self::order($value),
            ApiOptions::LIMIT    => fn ($value) => self::number($value),
            ApiOptions::OFFSET   => fn ($value) => self::number($value),
            ApiOptions::RELATED  => fn ($value) => self::names($value),
            ApiOptions::ID_FIELD => fn ($value) => self::names($value),
        ];

        $parts = [];
        foreach ($readers as $option => $read) {
            $value = ApiOptions::checkArray($option, $options);
            if ($value !== null && $value !== '') {
                $parts[] = $option . '=' . $read($value);
            }
        }

        return $parts;
    }

    /**
     * What is asked of related records: claims_by_member_id.fields=status. PHP and the database services have "_" for
     * the dot in the name of such an option.
     *
     * @return list<string>
     */
    private static function ofRelated(array $query): array
    {
        $related = ApiOptions::checkArray(ApiOptions::RELATED, $query);
        $parts = [];
        foreach (is_string($related) ? array_unique(array_map('trim', explode(',', $related))) : [] as $name) {
            foreach (self::isName($name) ? [ApiOptions::FIELDS, ApiOptions::ORDER, ApiOptions::GROUP] : [] as $option) {
                $value = $query[str_replace('.', '_', $name . '.' . $option)] ?? null;
                if ($value !== null && $value !== '') {
                    $parts[] = $name . '.' . $option . '=' . ($option === ApiOptions::ORDER ? self::order($value) : self::names($value, $option === ApiOptions::FIELDS));
                }
            }
        }

        return $parts;
    }

    /**
     * Options that came in the body, as the database services take them there: with a read that is sent as POST, or
     * beside the list of records. Anything else in a body is a record and is not looked at.
     */
    private static function bodyOptions(Request $request): array
    {
        $body = self::body($request);
        if (!$body || array_is_list($body)
            || !($request->isMethod('GET') || isset($body[config('df.resources_wrapper', 'resource')]) || isset($body[ApiOptions::IDS]))) {
            return [];
        }
        $out = [];
        foreach ([ApiOptions::FIELDS, ApiOptions::FILTER, ApiOptions::GROUP, ApiOptions::ORDER, ApiOptions::LIMIT, ApiOptions::OFFSET, ApiOptions::COUNT_ONLY] as $option) {
            $value = ApiOptions::checkArray($option, $body);
            if ($value !== null) {
                $out[$option] = is_int($value) ? (string) $value : $value;
            }
        }

        return $out;
    }

    /**
     * The path as it is kept. Values that are part of the path itself are left
     * out: a record looked up by another field than its key
     * (_table/members/<value>?id_field=email), and the arguments of a stored
     * procedure or function.
     */
    public static function path(Request $request, ?string $resource): ?string
    {
        if ($resource === null) {
            return null;
        }
        if (preg_match('#^(_table/[^/]+/).#', $resource, $m) && $request->query->has(ApiOptions::ID_FIELD)) {
            return $m[1] . Text::GAP;
        }
        if (preg_match('#^(_(?:proc|func)/[^(]*\()[^)]#', $resource, $m)) {
            return $m[1] . Text::GAP . ')';
        }

        return $resource;
    }

    /** Table name of a database path (_table/{name} or _schema/{name}). */
    public static function table(?string $resource): ?string
    {
        if ($resource && preg_match('#_(?:table|schema)/([^/?]+)#', $resource, $m)) {
            return Text::fit($m[1], 256);
        }

        return null;
    }

    /** A comma list of names; anything that is not one becomes "?". With $functions, SUM(amount) is one. */
    private static function names(mixed $value, bool $functions = false): string
    {
        if (!is_string($value)) {
            return '?';
        }

        $shape = '';
        foreach (explode(',', $value) as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            $next = ($shape === '' ? '' : ',') . ($name === ApiOptions::FIELDS_ALL || self::isName($name)
                ? $name
                : (($functions ? self::aggregate($name) : null) ?? '?'));
            if (mb_strlen($shape . $next) > self::MAX_NAMES) {
                return $shape . ',' . Text::GAP;
            }
            $shape .= $next;
        }

        return $shape === '' ? '?' : $shape;
    }

    /** SUM(amount) or COUNT(*), without the alias; null for anything else. */
    private static function aggregate(string $value): ?string
    {
        if (!preg_match('/^(SUM|COUNT|AVG|MIN|MAX)\s*\(\s*(DISTINCT\s+)?([^()]+?)\s*\)(?:\s+AS\s+\S+)?$/iu', $value, $m)
            || ($m[3] !== '*' && !self::isName($m[3]))) {
            return null;
        }

        return strtoupper($m[1]) . '(' . ($m[2] === '' ? '' : 'DISTINCT ') . $m[3] . ')';
    }

    private static function order(mixed $value): string
    {
        if (!is_string($value)) {
            return '?';
        }

        $shape = [];
        foreach (explode(',', $value) as $term) {
            $words = preg_split('/\s+/', trim($term));
            $direction = strtolower($words[1] ?? '');
            $shape[] = count($words) <= 2 && self::isName($words[0]) && in_array($direction, ['', 'asc', 'desc'], true)
                ? trim($words[0] . ' ' . $direction)
                : '?';
        }

        return implode(', ', $shape);
    }

    private static function number(mixed $value): string
    {
        return is_string($value) && preg_match('/^\d{1,9}$/', trim($value)) ? trim($value) : '?';
    }

    public static function isName(string $name): bool
    {
        return mb_strlen($name) <= 64 && preg_match('/^' . FilterShape::NAME . '$/Du', $name) === 1;
    }

    /** How many records the call named, by id or in its body. */
    private static function records(Request $request, array $query): ?int
    {
        $ids = $query[ApiOptions::IDS] ?? null;
        if (is_string($ids) && $ids !== '') {
            return count(explode(',', $ids));
        }

        $body = self::body($request);
        if (!$body) {
            return null;
        }
        if (array_is_list($body)) {
            return count($body);
        }
        foreach ([config('df.resources_wrapper', 'resource'), ApiOptions::IDS] as $list) {
            if (isset($body[$list]) && is_array($body[$list])) {
                return array_is_list($body[$list]) ? count($body[$list]) : 1;
            }
        }

        // A read sent as POST carries its options in the body, not a record.
        return $request->isMethod('GET') ? null : 1;
    }

    /** The JSON body, or null when there is none. */
    public static function body(Request $request): ?array
    {
        // Laravel has usually decoded it already.
        if ($request->isJson() && (int) $request->header('Content-Length') <= self::MAX_BODY_BYTES) {
            return $request->json()->all() ?: null;
        }
        $content = $request->getContent();
        if ($content === '' || strlen($content) > self::MAX_BODY_BYTES || !in_array($content[0], ['{', '['], true)) {
            return null;
        }
        $body = json_decode($content, true);

        return is_array($body) ? $body : null;
    }
}
