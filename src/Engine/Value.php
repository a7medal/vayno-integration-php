<?php

declare(strict_types=1);

namespace Vayno\Integration\Engine;

/**
 * Parsed JSON and XML keep objects as stdClass and lists as arrays, so that {} and [] stay
 * different. `null` stands for both "absent" and null where a definition treats them alike.
 */
final class Value
{
    public static function has(mixed $container, string $key): bool
    {
        if ($container instanceof \stdClass) {
            return property_exists($container, $key);
        }

        return is_array($container) && ($key === 'length' || (preg_match('/^(0|[1-9]\d*)$/D', $key) && array_key_exists((int) $key, $container)));
    }

    public static function get(mixed $container, string $key): mixed
    {
        if (!self::has($container, $key)) {
            return null;
        }
        if ($container instanceof \stdClass) {
            return $container->{$key};
        }

        return $key === 'length' ? count($container) : $container[(int) $key];
    }

    public static function path(mixed $value, string $path): mixed
    {
        foreach (explode('.', $path) as $part) {
            $value = self::get($value, $part);
        }

        return $value;
    }

    public static function set(\stdClass $target, string $path, mixed $value): void
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        foreach ($parts as $part) {
            if (!(($target->{$part} ?? null) instanceof \stdClass)) {
                $target->{$part} = new \stdClass();
            }
            $target = $target->{$part};
        }
        $target->{$last} = $value;
    }

    /** Every single value inside, as the text it travels as. @return list<string> */
    public static function leaves(mixed $value): array
    {
        if (is_array($value) || $value instanceof \stdClass) {
            $out = [];
            foreach ((array) $value as $item) {
                array_push($out, ...self::leaves($item));
            }

            return $out;
        }
        $s = Js::scalar($value);

        return $s === null ? [] : [$s];
    }

    public static function parseJson(string $text): mixed
    {
        return json_decode($text, false, 512, JSON_BIGINT_AS_STRING | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
