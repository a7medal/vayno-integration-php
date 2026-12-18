<?php

declare(strict_types=1);

namespace Vayno\Integration;

/**
 * VAYNO could not be reached, or did not answer, even after retrying.
 * For an operation this means: you do not know whether it was accepted. Call again later with
 * the SAME idempotency key; never with a new one.
 */
final class ConnectionException extends VaynoException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 'connection_error');
    }
}
