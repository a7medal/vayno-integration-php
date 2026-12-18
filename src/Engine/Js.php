<?php

declare(strict_types=1);

namespace Vayno\Integration\Engine;

/**
 * The few JavaScript behaviours a definition depends on. The managed service runs TypeScript:
 * a private run must produce the same bytes, so these are reproduced and not approximated.
 */
final class Js
{
    /** `String(value)` for a string, number or boolean. */
    public static function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_float($value)) {
            return self::number($value);
        }

        return $value === null ? 'null' : (string) $value;
    }

    /** `typeof value` is string, number or boolean. */
    public static function scalar(mixed $value): ?string
    {
        return is_string($value) || is_int($value) || is_float($value) || is_bool($value) ? self::text($value) : null;
    }

    public static function number(float $n): string
    {
        if (is_nan($n)) {
            return 'NaN';
        }
        if (is_infinite($n)) {
            return $n > 0 ? 'Infinity' : '-Infinity';
        }
        if ($n == 0.0) {
            return '0';
        }
        // json_encode gives the shortest digits; only the notation differs.
        preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/', (string) json_encode($n), $m);
        $whole = $m[2];
        $digits = $whole . ($m[3] ?? '');
        $point = strlen($whole) + (int) ($m[4] ?? 0);
        $leading = strlen($digits) - strlen(ltrim($digits, '0'));
        $digits = rtrim(substr($digits, $leading), '0');
        $point -= $leading;
        $k = strlen($digits);

        if ($k <= $point && $point <= 21) {
            return $m[1] . $digits . str_repeat('0', $point - $k);
        }
        if (0 < $point && $point <= 21) {
            return $m[1] . substr($digits, 0, $point) . '.' . substr($digits, $point);
        }
        if (-6 < $point && $point <= 0) {
            return $m[1] . '0.' . str_repeat('0', -$point) . $digits;
        }
        $exponent = $point - 1;

        return $m[1] . $digits[0] . ($k > 1 ? '.' . substr($digits, 1) : '') . 'e' . ($exponent >= 0 ? '+' : '') . $exponent;
    }

    /** `Number(value)`; NaN when it is not a number. */
    public static function toNumber(mixed $value): int|float
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return (int) $value;
        }
        $s = self::trim((string) $value);
        if ($s === '') {
            return 0;
        }
        if (preg_match('/^0[xX]([0-9a-fA-F]+)$/D', $s, $m)) {
            return hexdec($m[1]);
        }

        return preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/D', $s) ? (float) $s : NAN;
    }

    public static function trim(string $s): string
    {
        return preg_replace('/^[\s\x{00A0}\x{FEFF}]+|[\s\x{00A0}\x{FEFF}]+$/uD', '', mb_scrub($s, 'UTF-8'));
    }

    /** `JSON.stringify`, without spaces. */
    public static function json(mixed $value): string
    {
        if (is_float($value)) {
            return is_finite($value) ? self::number($value) : 'null';
        }
        if (is_array($value) && array_is_list($value)) {
            return '[' . implode(',', array_map(self::json(...), $value)) . ']';
        }
        if (is_array($value) || $value instanceof \stdClass) {
            $parts = [];
            foreach ((array) $value as $key => $item) {
                $parts[] = self::json((string) $key) . ':' . self::json($item);
            }

            return '{' . implode(',', $parts) . '}';
        }
        if (is_string($value)) {
            $value = mb_scrub($value, 'UTF-8');
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    public static function uriComponent(string $s): string
    {
        return strtr(rawurlencode($s), ['%21' => '!', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*']);
    }

    /** `new URLSearchParams(pairs).toString()` @param list<array{string,string}> $pairs */
    public static function form(array $pairs): string
    {
        $encode = static fn (string $s) => str_replace('%2A', '*', urlencode($s));

        return implode('&', array_map(static fn (array $p) => $encode($p[0]) . '=' . $encode($p[1]), $pairs));
    }

    /** `value.length`: UTF-16 units. */
    public static function length(string $s): int
    {
        return intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** `value.slice(0, max)` */
    public static function cut(string $s, int $max): string
    {
        return self::length($s) <= $max
            ? $s
            : mb_convert_encoding(substr(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8'), 0, $max * 2), 'UTF-8', 'UTF-16LE');
    }
}
