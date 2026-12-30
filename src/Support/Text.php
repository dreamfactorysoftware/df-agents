<?php

namespace DreamFactory\Core\Agents\Support;

/**
 * Text on its way into a ledger column.
 */
final class Text
{
    public const GAP = "\u{2026}";

    /**
     * $value in at most $length characters that every system database stores:
     * valid UTF-8 (PostgreSQL), no control characters, nothing outside the
     * three-byte range (MySQL's utf8 columns). Null when nothing is left.
     */
    public static function fit(?string $value, int $length): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = mb_scrub($value, 'UTF-8');
        $value = preg_replace(['/[\x{10000}-\x{10FFFF}]/u', '/[\x00-\x1F\x7F]+/u'], ['?', ' '], $value);
        $value = trim((string) $value);
        if (mb_strlen($value) > $length) {
            $value = mb_substr($value, 0, $length - 1) . self::GAP;
        }

        return $value === '' ? null : $value;
    }
}
