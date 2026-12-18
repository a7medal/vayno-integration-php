<?php

declare(strict_types=1);

namespace Vayno\Integration;

/** One HTTP attempt. Redirects are never followed: the key must not travel to another address. */
final class CurlTransport
{
    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string}
     */
    public function __invoke(string $method, string $url, array $headers, ?string $body, int $timeoutMs): array
    {
        $handle = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_NOSIGNAL => true,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);
        $answer = curl_exec($handle);
        if (!is_string($answer)) {
            throw new ConnectionException(curl_error($handle) ?: 'no answer');
        }

        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $answer];
    }
}
