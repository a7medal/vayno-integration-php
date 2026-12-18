<?php

declare(strict_types=1);

namespace Vayno\Integration\Engine;

/**
 * The only network door of a private run. A provider address comes from a definition that VAYNO
 * sends, so it is never trusted on its own:
 *  - the host must be one the company listed in allowHosts (exact name);
 *  - the name is resolved here and every address must be public;
 *  - the connection uses the address that was checked (no DNS rebinding), never a proxy;
 *  - no redirect is followed and the answer is capped.
 */
final class GuardedTransport
{
    private const MAX_BYTES = 1024 * 1024;

    /** @var array<string,true> */
    private array $allowed;
    /** @var callable(string):list<string> */
    private $resolve;

    /**
     * @param list<string> $allowHosts
     * @param callable(string):list<string>|null $resolve Tests only: replaces name resolution.
     */
    public function __construct(array $allowHosts, ?callable $resolve = null)
    {
        $this->allowed = self::hosts($allowHosts);
        $this->resolve = $resolve ?? static fn (string $host) => [
            ...(gethostbynamel($host) ?: []),
            ...array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        ];
    }

    /** @return array<string,true> */
    public static function hosts(array $hosts): array
    {
        $set = [];
        foreach ($hosts as $host) {
            $h = strtolower(trim((string) $host));
            if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $h) || filter_var($h, FILTER_VALIDATE_IP)) {
                throw new GuardException("allowHosts: \"{$host}\" is not an exact host name");
            }
            $set[$h] = true;
        }

        return $set;
    }

    public static function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            [$a, $b, $c] = array_map('intval', explode('.', $address));

            return !($a === 0 || $a === 10 || $a === 127 || $a >= 224
                || ($a === 100 && $b >= 64 && $b <= 127)
                || ($a === 169 && $b === 254)
                || ($a === 172 && $b >= 16 && $b <= 31)
                || ($a === 192 && $b === 168)
                || ($a === 192 && $b === 0 && $c === 0)
                || ($a === 198 && ($b === 18 || $b === 19)));
        }
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return false;
        }
        $bytes = inet_pton($address);
        if (substr($bytes, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return self::isPublicAddress(inet_ntop(substr($bytes, 12)));
        }
        $first = ord($bytes[0]);

        return !(substr($bytes, 0, 12) === str_repeat("\0", 12)
            || ($first & 0xfe) === 0xfc
            || ($first === 0xfe && (ord($bytes[1]) & 0x80) === 0x80)
            || $first === 0xff);
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string}
     */
    public function __invoke(string $method, string $url, array $headers, ?string $body, int $timeoutMs): array
    {
        $u = parse_url($url) ?: [];
        $host = strtolower($u['host'] ?? '');
        if (strtolower($u['scheme'] ?? '') !== 'https' || ($u['port'] ?? 443) !== 443 || isset($u['user']) || isset($u['pass'])) {
            throw new GuardException('Only plain https addresses are allowed');
        }
        if (!isset($this->allowed[$host])) {
            throw new GuardException("Host not in allowHosts: {$host}");
        }
        $addresses = ($this->resolve)($host);
        if ($addresses === [] || array_filter($addresses, static fn ($a) => !self::isPublicAddress($a)) !== []) {
            throw new GuardException("Host resolves to a non-public address: {$host}");
        }
        $pinned = str_contains($addresses[0], ':') ? "[{$addresses[0]}]" : $addresses[0];

        $lines = [];
        foreach ($headers as $name => $value) {
            // A value with a line break would add headers of its own.
            if (preg_match('/[\r\n\0]/', $name . $value)) {
                throw new GuardException('A header holds a line break');
            }
            $lines[] = $value === '' ? "{$name};" : "{$name}: {$value}";
        }
        $lines[] = 'Expect:';
        $answer = '';
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RESOLVE => ["{$host}:443:{$pinned}"],
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function ($h, string $chunk) use (&$answer): int {
                if (strlen($answer) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $answer .= $chunk;

                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        if (curl_exec($handle) === false) {
            throw new GuardException(curl_error($handle) ?: 'no answer');
        }

        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $answer];
    }
}
