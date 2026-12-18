<?php

declare(strict_types=1);

namespace Vayno\Integration\Engine;

/** The parts of the service's schema rules that a run needs: shaping the answer and finding secrets. */
final class Schema
{
    private const ITEMS = 500;
    private const STRING = 4000;

    /** What must never appear in a trace: sensitive fields and all they contain. @return list<string> */
    public static function sensitiveValues(mixed $properties, mixed $value): array
    {
        $out = [];
        $walk = static function (mixed $rule, mixed $v) use (&$walk, &$out): void {
            if ($v === null || !$rule instanceof \stdClass) {
                return;
            }
            if (!empty($rule->sensitive)) {
                array_push($out, ...Value::leaves($v));
            } elseif (($rule->type ?? '') === 'object' && $v instanceof \stdClass) {
                foreach ((array) ($rule->properties ?? []) as $key => $child) {
                    $walk($child, Value::get($v, (string) $key));
                }
            } elseif (($rule->type ?? '') === 'array' && is_array($v)) {
                foreach ($v as $item) {
                    $walk($rule->items ?? null, $item);
                }
            }
        };
        $walk((object) ['type' => 'object', 'properties' => $properties], $value);

        return $out;
    }

    /**
     * Brings a provider answer into the output schema. Fields that do not fit are left out.
     *
     * @return array{0:\stdClass,1:list<array{field:string,message:string}>}
     */
    public static function conform(\stdClass $schema, \stdClass $value): array
    {
        $problems = [];
        $output = self::object($schema->properties ?? new \stdClass(), $schema->required ?? [], $value, '', $problems);

        return [$output, array_slice($problems, 0, 30)];
    }

    private static function object(mixed $properties, array $required, \stdClass $value, string $prefix, array &$problems): \stdClass
    {
        $out = new \stdClass();
        foreach ((array) $properties as $key => $rule) {
            $key = (string) $key;
            $v = Value::get($value, $key);
            if ($v === null) {
                if (in_array($key, $required, true)) {
                    $problems[] = ['field' => $prefix . $key, 'message' => 'missing from the provider answer'];
                }
                continue;
            }
            [$kept, $v] = self::field($rule, $v, $prefix . $key, $problems);
            if ($kept) {
                $out->{$key} = $v;
            }
        }

        return $out;
    }

    /** @return array{0:bool,1:mixed} */
    private static function field(\stdClass $rule, mixed $v, string $path, array &$problems): array
    {
        if ($rule->type === 'object') {
            if ($v === '') {
                $v = new \stdClass();
            }
            if (!$v instanceof \stdClass) {
                $problems[] = ['field' => $path, 'message' => 'must be an object'];

                return [false, null];
            }

            return [true, self::object($rule->properties ?? new \stdClass(), $rule->required ?? [], $v, "{$path}.", $problems)];
        }
        if ($rule->type === 'array') {
            $list = is_array($v) ? $v : ($v === '' || $v === null ? [] : [$v]);
            $max = $rule->maxItems ?? self::ITEMS;
            if (count($list) > $max) {
                $problems[] = ['field' => $path, 'message' => "only the first {$max} items were kept"];
            }
            $out = [];
            foreach (array_slice($list, 0, $max) as $i => $item) {
                [$kept, $item] = self::field($rule->items, $item, "{$path}.{$i}", $problems);
                if ($kept) {
                    $out[] = $item;
                }
            }

            return [true, $out];
        }
        if (($rule->type === 'number' || $rule->type === 'integer') && is_string($v) && Js::trim($v) !== '') {
            $v = Js::toNumber($v);
        } elseif ($rule->type === 'boolean' && ($v === 'true' || $v === 'false')) {
            $v = $v === 'true';
        } elseif ($rule->type === 'string' && (is_int($v) || is_float($v) || is_bool($v))) {
            $v = Js::text($v);
        }
        $message = self::valueProblem($rule, $v);
        if ($message !== null) {
            $problems[] = ['field' => $path, 'message' => $message];

            return [false, null];
        }

        return [true, $v];
    }

    private static function valueProblem(\stdClass $rule, mixed $v): ?string
    {
        if ($rule->type === 'string') {
            if (!is_string($v)) {
                return 'must be a string';
            }
            if (Js::length($v) > ($rule->maxLength ?? self::STRING)) {
                return 'too long';
            }
            if (isset($rule->minLength) && Js::length($v) < $rule->minLength) {
                return 'too short';
            }
            if (!empty($rule->pattern) && !self::matches($rule->pattern, $v)) {
                return 'invalid format';
            }
        } elseif ($rule->type === 'boolean') {
            if (!is_bool($v)) {
                return 'must be true or false';
            }
        } else {
            if (!(is_int($v) || is_float($v)) || !is_finite((float) $v)) {
                return 'must be a number';
            }
            if ($rule->type === 'integer' && floor((float) $v) != $v) {
                return 'must be an integer';
            }
            if (isset($rule->minimum) && $v < $rule->minimum) {
                return 'too small';
            }
            if (isset($rule->maximum) && $v > $rule->maximum) {
                return 'too large';
            }
        }
        if (isset($rule->enum)) {
            foreach ($rule->enum as $accepted) {
                if ($accepted === $v || ((is_int($v) || is_float($v)) && (is_int($accepted) || is_float($accepted)) && $accepted == $v)) {
                    return null;
                }
            }

            return 'not an accepted value';
        }

        return null;
    }

    /** A JavaScript pattern (without flags): \d and \w stay ASCII. */
    private static function matches(string $pattern, string $subject): bool
    {
        $inClass = false;
        $regex = preg_replace_callback('/\\\\.|\[|\]|~/s', static function (array $m) use (&$inClass): string {
            $t = $m[0];
            if ($t === '[' && !$inClass) {
                $inClass = true;
            } elseif ($t === ']') {
                $inClass = false;
            }

            return match ($t) {
                '\d' => $inClass ? '0-9' : '[0-9]',
                '\w' => $inClass ? 'A-Za-z0-9_' : '[A-Za-z0-9_]',
                '\D' => $inClass ? '\D' : '[^0-9]',
                '\W' => $inClass ? '\W' : '[^A-Za-z0-9_]',
                '~' => '\~',
                default => $t,
            };
        }, $pattern);

        // A pattern PCRE cannot read never accepts a value.
        return @preg_match("~{$regex}~uD", $subject) === 1;
    }
}
