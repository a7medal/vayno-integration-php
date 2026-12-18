<?php

declare(strict_types=1);

namespace Vayno\Integration\Engine;

/** A provider address: what `new URL()` and `urlProblem` do in the service, for public https only. */
final class Url
{
    private const PRIVATE_SUFFIX = '/\.(local|localhost|internal|lan|home|arpa|invalid|onion)$/D';
    private const OWN_HOSTS = '/(^|\.)(vayno-tech\.com|supabase\.co|supabase\.in)$/D';

    private ?array $params = null;

    private function __construct(public readonly string $host, private string $pathname, private string $query)
    {
    }

    /** Why the address is refused, or null when it is an acceptable public https address. */
    public static function problem(mixed $value): ?string
    {
        if (!is_string($value) || Js::length($value) > 500) {
            return 'not an address';
        }
        $u = preg_match('/[\s\\\\\x00-\x1f]/', $value) ? false : parse_url($value);
        if ($u === false || !isset($u['scheme'], $u['host'])) {
            return 'not an address';
        }
        if (strtolower($u['scheme']) !== 'https') {
            return 'must start with https://';
        }
        if (isset($u['user']) || isset($u['pass'])) {
            return 'must not contain a user name or password';
        }
        if (isset($u['port']) && $u['port'] !== 443) {
            return 'only the default https port is allowed';
        }
        $host = preg_replace('/\.$/D', '', strtolower($u['host']));
        $labels = explode('.', $host);
        // A numeric last label makes the whole host an IPv4 address, however it is written.
        if (str_starts_with($host, '[') || preg_match('/^([0-9]+|0x[0-9a-f]*)$/D', end($labels))) {
            return 'IP addresses are not allowed';
        }
        if (!preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/D', $host) || preg_match(self::PRIVATE_SUFFIX, $host)) {
            return 'the host is not public';
        }

        return preg_match(self::OWN_HOSTS, $host) ? 'this host is not allowed' : null;
    }

    /** `new URL(base without trailing slashes + path)`, for a base that passed `problem`. */
    public static function join(string $base, string $path): self
    {
        $full = rtrim($base, '/') . $path;
        $u = parse_url($full);
        if ($u === false || !isset($u['host'])) {
            throw new \RuntimeException('address not allowed');
        }
        $segments = [];
        $parts = explode('/', $u['path'] ?? '/');
        array_shift($parts);
        $last = count($parts) - 1;
        foreach ($parts as $i => $part) {
            $dot = str_ireplace('%2e', '.', $part);
            if ($dot === '..') {
                array_pop($segments);
            }
            if ($dot === '.' || $dot === '..') {
                if ($i === $last) {
                    $segments[] = '';
                }
                continue;
            }
            $segments[] = self::escape($part, '"<>`{}#?');
        }

        return new self(strtolower($u['host']), '/' . implode('/', $segments), self::escape($u['query'] ?? '', '"<>#\''));
    }

    private static function escape(string $s, string $set): string
    {
        return preg_replace_callback('/[^\x21-\x7e]|[' . preg_quote($set, '/') . ']/', static fn ($m) => sprintf('%%%02X', ord($m[0])), $s);
    }

    /** `url.searchParams.set(name, value)` */
    public function setParam(string $name, string $value): void
    {
        if ($this->params === null) {
            $this->params = [];
            foreach (explode('&', $this->query) as $pair) {
                if ($pair !== '') {
                    [$k, $v] = explode('=', $pair, 2) + [1 => ''];
                    $this->params[] = [urldecode($k), urldecode($v)];
                }
            }
        }
        $out = [];
        $done = false;
        foreach ($this->params as $pair) {
            if ($pair[0] !== $name) {
                $out[] = $pair;
            } elseif (!$done) {
                $out[] = [$name, $value];
                $done = true;
            }
        }
        if (!$done) {
            $out[] = [$name, $value];
        }
        $this->params = $out;
        $this->query = Js::form($out);
    }

    public function pathname(): string
    {
        return $this->pathname;
    }

    /** Without the leading "?". */
    public function query(): string
    {
        return $this->query;
    }

    public function __toString(): string
    {
        return "https://{$this->host}{$this->pathname}" . ($this->query === '' ? '' : "?{$this->query}");
    }
}
