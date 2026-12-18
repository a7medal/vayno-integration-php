<?php

declare(strict_types=1);

namespace Vayno\Integration\Engine;

/**
 * The same small XML writer and reader as the service. DTDs and custom entities are refused,
 * so entity expansion and external references are impossible.
 */
final class Xml
{
    private const NAME = '/^[A-Za-z_][A-Za-z0-9_:-]*$/D';
    private const MAX_DEPTH = 30;

    /** The object must have exactly one key: the document element. */
    public static function write(\stdClass $value): string
    {
        $roots = array_keys((array) $value);
        if (count($roots) !== 1) {
            throw new \RuntimeException('an XML body needs exactly one root element');
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . self::element((string) $roots[0], $value->{$roots[0]}, 0);
    }

    private static function element(string $name, mixed $value, int $depth): string
    {
        if (!preg_match(self::NAME, $name) || $depth > self::MAX_DEPTH) {
            throw new \RuntimeException("invalid XML element: {$name}");
        }
        if (is_array($value)) {
            return implode('', array_map(static fn ($v) => self::element($name, $v, $depth), $value));
        }
        if ($value instanceof \stdClass) {
            $inner = '';
            foreach ((array) $value as $key => $item) {
                $inner .= self::element((string) $key, $item, $depth + 1);
            }
        } else {
            $inner = strtr(Js::text($value), ['<' => '&lt;', '>' => '&gt;', '&' => '&amp;', '"' => '&quot;', "'" => '&apos;']);
        }

        return "<{$name}>{$inner}</{$name}>";
    }

    private static function unescape(string $s): string
    {
        return preg_replace_callback('/&(#x[0-9a-fA-F]+|#[0-9]+|[a-z]+);/', static function (array $m): string {
            $e = $m[1];
            if ($e[0] !== '#') {
                return ['lt' => '<', 'gt' => '>', 'amp' => '&', 'quot' => '"', 'apos' => "'"][$e] ?? $m[0];
            }
            $code = $e[1] === 'x' ? hexdec(substr($e, 2)) : (int) substr($e, 1);
            if ($code > 0x10ffff) {
                return $m[0];
            }
            $char = mb_chr((int) $code, 'UTF-8');

            return $char === false ? "\u{FFFD}" : $char;
        }, $s);
    }

    private static function add(\stdClass $target, string $key, mixed $value): void
    {
        if ($key === '__proto__') {
            throw new \RuntimeException('invalid XML element');
        }
        if (!property_exists($target, $key)) {
            $target->{$key} = $value;
        } elseif (is_array($target->{$key})) {
            $target->{$key}[] = $value;
        } else {
            $target->{$key} = [$target->{$key}, $value];
        }
    }

    /** `<a x="1"><b>2</b></a>` becomes `{a: {"@x": "1", b: "2"}}`. Throws on malformed input. */
    public static function parse(string $source): \stdClass
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $source)) {
            throw new \RuntimeException('document type declarations are not accepted');
        }
        $token = '/<!--[\s\S]*?-->|<\?[\s\S]*?\?>|<!\[CDATA\[([\s\S]*?)\]\]>|<\/([^\s>]+)\s*>|<([^\s\/>!?]+)((?:\s+[^\s=\/>]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))*)\s*(\/?)>|([^<]+)|(<)/';
        if (preg_match_all($token, $source, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
            throw new \RuntimeException('malformed XML');
        }
        $node = static fn (string $name) => (object) ['name' => $name, 'children' => new \stdClass(), 'text' => '', 'count' => 0];
        $root = $node('');
        $stack = [$root];
        $close = static function () use (&$stack): void {
            $done = array_pop($stack);
            $parent = end($stack);
            self::add($parent->children, $done->name, $done->count ? $done->children : Js::trim($done->text));
            $parent->count++;
        };
        foreach ($matches as $m) {
            [$cdata, $closing, $opening, $attributes, $selfClosing, $text, $stray] = array_pad(array_slice($m, 1), 7, null);
            $top = end($stack);
            if ($stray !== null) {
                throw new \RuntimeException('malformed XML');
            }
            if ($cdata !== null) {
                $top->text .= $cdata;
            } elseif ($text !== null) {
                $top->text .= self::unescape($text);
            } elseif ($closing !== null) {
                if (count($stack) < 2 || $top->name !== $closing) {
                    throw new \RuntimeException('malformed XML');
                }
                $close();
            } elseif ($opening !== null) {
                if (count($stack) > self::MAX_DEPTH) {
                    throw new \RuntimeException('XML too deep');
                }
                $child = $node($opening);
                preg_match_all('/([^\s=]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $attributes ?? '', $pairs, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
                foreach ($pairs as $a) {
                    self::add($child->children, "@{$a[1]}", self::unescape($a[2] ?? $a[3] ?? ''));
                    $child->count++;
                }
                $stack[] = $child;
                if ($selfClosing === '/') {
                    $close();
                }
            }
        }
        if (count($stack) !== 1 || !$root->count) {
            throw new \RuntimeException('malformed XML');
        }

        return $root->children;
    }
}
