<?php

namespace DreamFactory\Core\Agents\Support;

use Illuminate\Http\Request;

/**
 * Which personal data fields an answer held, by name: those that went out
 * masked and those that went out as they are, and of which of the masked ones
 * nothing came. Data masking leaves them on the request; without it, or for a call it did not look at, nothing is known.
 */
final class PersonalFields
{
    /** Request attribute: ['masked' => string[], 'real' => string[], 'none' => string[]]; `none` is part of `masked` */
    public const ATTRIBUTE = 'dm.fields';

    public const MASKED = 'masked';
    public const REAL = 'real';
    public const NONE = 'none';

    /** Bits of the column `personal`; 0 when no such field was answered, null when it is not known. */
    private const BITS = [self::MASKED => 1, self::REAL => 2];

    /** Names kept for each kind, so that a wide table can be asked about column by column. */
    public const MAX_NAMES = 200;
    /** Names shown for each kind. */
    public const MAX_SHOWN = 20;
    private const MAX_NAME = 128;
    private const MAX_BYTES = 30000;

    /** @return array{masked_fields: ?string, real_fields: ?string, personal: ?int} ledger columns */
    public static function columns(Request $request): array
    {
        $fields = $request->attributes->get(self::ATTRIBUTE);
        if (!is_array($fields)) {
            return ['masked_fields' => null, 'real_fields' => null, 'personal' => null];
        }

        $masked = self::names($fields[self::MASKED] ?? []);
        $real = self::names($fields[self::REAL] ?? []);

        return [
            'masked_fields' => self::write($masked),
            'real_fields'   => self::write($real),
            'personal'      => ($masked ? self::BITS[self::MASKED] : 0) | ($real ? self::BITS[self::REAL] : 0),
        ];
    }

    /** @return string|null for the ledger column `none_fields`; null without masked fields, or when it is not known */
    public static function noneOf(Request $request): ?string
    {
        $fields = $request->attributes->get(self::ATTRIBUTE);
        $masked = is_array($fields) && isset($fields[self::NONE]) ? self::names($fields[self::MASKED] ?? []) : [];

        return $masked === [] ? null : self::write(array_values(array_intersect(self::names($fields[self::NONE]), $masked)));
    }

    /** @return string[]|null the first names; null when it is not known */
    public static function read(?string $column): ?array
    {
        $names = self::readAll($column);

        return $names === null ? null : array_slice($names, 0, self::MAX_SHOWN);
    }

    /** @return string[]|null null when it is not known */
    public static function readAll(?string $column): ?array
    {
        $names = $column === null ? null : json_decode($column, true);

        return is_array($names) ? $names : null;
    }

    /** @return int[] values of the column `personal` for calls that answered with $kind of fields, or Reads::ANY or NONE */
    public static function valuesWith(string $kind): array
    {
        return match ($kind) {
            Reads::NONE => [0],
            Reads::ANY  => [1, 2, 3],
            default     => array_values(array_filter([1, 2, 3], fn (int $value) => ($value & self::BITS[$kind]) !== 0)),
        };
    }

    /** @return string[] */
    public static function kinds(): array
    {
        return array_keys(self::BITS);
    }

    private static function names(mixed $names): array
    {
        $fitted = array_map(
            fn ($name) => is_string($name) ? Text::fit($name, self::MAX_NAME) : null,
            array_slice(is_array($names) ? array_values($names) : [], 0, self::MAX_NAMES)
        );

        $names = array_values(array_unique(array_filter($fitted, fn (?string $name) => $name !== null)));
        while (strlen(self::write($names)) > self::MAX_BYTES) {
            array_pop($names);
        }

        return $names;
    }

    public static function write(array $names): string
    {
        return json_encode($names, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
