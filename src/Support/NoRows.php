<?php

namespace DreamFactory\Core\Agents\Support;

use Illuminate\Http\Request;

/**
 * Why a call that was allowed may have found nothing: covered columns its
 * filter or a link between tables used, by name. Data masking leaves them on
 * the request; without it, or when there is nothing to say, there are none.
 */
final class NoRows
{
    /** Request attribute: ['filter' => string[], 'compared' => string[], 'link' => [['related' => string, 'column' => string]]] */
    public const ATTRIBUTE = 'dm.no_rows';

    private const LISTS = ['filter', 'compared'];
    private const MAX_NAMES = 20;
    private const MAX_NAME = 128;

    /** @return string|null for the ledger column `no_rows` */
    public static function of(Request $request): ?string
    {
        $said = $request->attributes->get(self::ATTRIBUTE);
        if (!is_array($said)) {
            return null;
        }
        $kept = [];
        foreach (self::LISTS as $list) {
            $names = array_map(self::name(...), self::few($said[$list] ?? null));
            $kept[$list] = array_values(array_unique(array_filter($names, fn (?string $name) => $name !== null)));
        }
        $kept['link'] = [];
        foreach (self::few($said['link'] ?? null) as $link) {
            $related = self::name(is_array($link) ? $link['related'] ?? null : null);
            $column = self::name(is_array($link) ? $link['column'] ?? null : null);
            if ($related !== null && $column !== null) {
                $kept['link'][] = ['related' => $related, 'column' => $column];
            }
        }

        return array_filter($kept) === [] ? null : json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{filter: string[], compared: string[], link: array<array{related: string, column: string}>}|null */
    public static function read(?string $column): ?array
    {
        $said = $column === null ? null : json_decode($column, true);

        return is_array($said) ? $said + ['filter' => [], 'compared' => [], 'link' => []] : null;
    }

    private static function few(mixed $list): array
    {
        return array_slice(is_array($list) ? array_values($list) : [], 0, self::MAX_NAMES);
    }

    private static function name(mixed $name): ?string
    {
        return is_string($name) && $name !== '' ? Text::fit($name, self::MAX_NAME) : null;
    }
}
