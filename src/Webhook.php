<?php

declare(strict_types=1);

namespace Vayno\Integration;

/** `Vayno-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256(secret, t + "." + raw body)>` */
final class Webhook
{
    /**
     * Checks a notification and returns it. Pass the body exactly as received
     * (`file_get_contents('php://input')`), before any JSON parsing.
     * De-duplicate on `id`: a notification can arrive twice.
     *
     * @return array<string,mixed>
     * @throws SignatureException when it must not be trusted
     */
    public static function verify(
        string $rawBody,
        ?string $signature,
        #[\SensitiveParameter] string $secret,
        int $toleranceSeconds = 300,
        ?int $now = null,
    ): array {
        if ($secret === '') {
            throw new SignatureException('No webhook secret was given');
        }
        if (preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/D', trim($signature ?? ''), $match) !== 1) {
            throw new SignatureException('Missing or malformed Vayno-Signature header');
        }
        if (!hash_equals(hash_hmac('sha256', $match[1] . '.' . $rawBody, $secret), $match[2])) {
            throw new SignatureException('The signature does not match this body and secret');
        }
        if (abs(($now ?? time()) - (int) $match[1]) > $toleranceSeconds) {
            throw new SignatureException('The notification is too old');
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new SignatureException('The signed body is not JSON');
        }

        return $event;
    }

    /** The header VAYNO would send for this body. Meant for testing your handler. */
    public static function sign(#[\SensitiveParameter] string $secret, string $rawBody, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return "t={$timestamp},v1=" . hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);
    }
}
