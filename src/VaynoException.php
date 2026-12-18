<?php

declare(strict_types=1);

namespace Vayno\Integration;

/** The API refused a request. `errorCode` is stable: branch on it, not on the message. */
class VaynoException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        /** HTTP status; 0 when no answer was received. */
        public readonly int $status = 0,
        /** The request field at fault, such as `input.amount`. */
        public readonly ?string $field = null,
        /** Quote it to support. */
        public readonly ?string $requestId = null,
    ) {
        parent::__construct($message);
    }
}
