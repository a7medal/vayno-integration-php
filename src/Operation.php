<?php

declare(strict_types=1);

namespace Vayno\Integration;

/**
 * `status` is one of:
 * - succeeded: the provider accepted the request. It does not mean money has arrived.
 * - failed: refused, or nothing left VAYNO.
 * - unknown: it may have reached the provider. Never send it again without checking there.
 * - processing: not finished yet.
 */
final class Operation
{
    /**
     * @param array<string,mixed>|null $output
     * @param array{code:string,message:string}|null $error
     */
    public function __construct(
        public readonly string $id,
        public readonly string $capability,
        public readonly string $status,
        public readonly ?string $provider,
        public readonly ?array $output,
        public readonly ?string $providerReference,
        public readonly ?string $reference,
        public readonly ?array $error,
        public readonly string $createdAt,
        public readonly ?string $completedAt,
    ) {
    }

    /** Unknown fields are ignored: /v1 only ever adds to its answers. */
    public static function fromArray(array $data): self
    {
        if (!is_string($data['id'] ?? null) || !is_string($data['status'] ?? null)) {
            throw new VaynoException('The answer is not an operation: check the base URL', 'invalid_response');
        }

        return new self(
            $data['id'],
            (string) ($data['capability'] ?? ''),
            $data['status'],
            $data['provider'] ?? null,
            $data['output'] ?? null,
            $data['provider_reference'] ?? null,
            $data['reference'] ?? null,
            $data['error'] ?? null,
            (string) ($data['created_at'] ?? ''),
            $data['completed_at'] ?? null,
        );
    }

    public function succeeded(): bool
    {
        return $this->status === 'succeeded';
    }

    public function failed(): bool
    {
        return $this->status === 'failed';
    }

    /** Neither done nor refused: check later, never send it again. */
    public function pending(): bool
    {
        return !$this->succeeded() && !$this->failed();
    }
}
