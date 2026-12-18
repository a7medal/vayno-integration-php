<?php

declare(strict_types=1);

namespace Vayno\Integration;

use Vayno\Integration\Engine\GuardedTransport;
use Vayno\Integration\Engine\GuardException;
use Vayno\Integration\Engine\Runner;

/**
 * Private execution: when a connection is set to run on your server, these secrets are used
 * here, the provider is called from here, and VAYNO only receives the mapped result.
 */
final class PrivateExecution
{
    /** Bump together with the service's ENGINE_VERSION when the engine contract changes. */
    public const ENGINE_VERSION = 1;

    /** @var callable|null */
    private $transport;

    /**
     * @param array<string,array<string,string>> $secrets By capability name, for example
     *        ['payment.create' => ['token' => '…']]. They never leave this server.
     * @param list<string> $allowHosts Every provider host this server may call, exact names.
     * @param callable|null $transport Tests only.
     */
    public function __construct(
        #[\SensitiveParameter] private readonly array $secrets,
        private readonly array $allowHosts,
        ?callable $transport = null,
    ) {
        $this->transport = $transport;
    }

    public function __debugInfo(): array
    {
        return ['allowHosts' => $this->allowHosts];
    }

    /**
     * Nothing here depends on the secrets: the report holds only what the capability declares.
     *
     * @return array<string,mixed>
     */
    public function run(string $capability, \stdClass $work): array
    {
        if (($work->engine ?? null) !== self::ENGINE_VERSION) {
            throw new VaynoException('This library cannot run this definition (engine version differs): update vayno/integration', 'engine_mismatch');
        }
        try {
            $allowed = GuardedTransport::hosts($this->allowHosts);
        } catch (GuardException $e) {
            throw new VaynoException($e->getMessage(), 'invalid_config');
        }
        if ($allowed === []) {
            throw new VaynoException('Private execution needs allowHosts (the provider hosts this server may call)', 'invalid_config');
        }
        $hosts = $work->hosts ?? [];
        $outside = array_filter($hosts, static fn ($h) => !isset($allowed[strtolower($h)]));
        if ($hosts === [] || $outside !== []) {
            $named = implode(', ', $outside) ?: 'no host';
            throw new VaynoException("The definition asks to contact {$named}, which is not in allowHosts. Nothing was sent", 'host_not_allowed');
        }
        $credentials = $this->secrets[$capability] ?? null;
        if ($credentials === null) {
            throw new VaynoException("No secrets configured for {$capability}. Nothing was sent", 'private_not_configured');
        }

        try {
            $result = Runner::run(
                $work->spec,
                $work->input,
                array_map('strval', $credentials),
                $work->operation_id,
                $work->input_schema,
                $work->output_schema,
                $this->transport ?? new GuardedTransport($this->allowHosts),
            );
        } catch (\Throwable) {
            // Whether anything left this server is unknown: report it as such, never retry.
            return ['status' => 'unknown', 'error' => ['code' => 'outcome_unknown', 'message' => 'Execution was interrupted']];
        }

        return self::report($result);
    }

    /** @return array<string,mixed> */
    public static function report(array $result): array
    {
        // A step that must be checked later cannot be followed from here.
        $pending = !empty($result['pending']);
        $status = $pending ? 'unknown' : $result['status'];
        $report = ['status' => $status];
        if (($result['providerReference'] ?? '') !== '') {
            $report['provider_reference'] = $result['providerReference'];
        }
        if ($status !== 'succeeded') {
            $report['error'] = [
                'code' => $result['code'] ?? ($pending ? 'pending_outside_vayno' : 'outcome_unknown'),
                'message' => $result['message'] ?? 'The provider did not confirm',
            ];
        } elseif (isset($result['output'])) {
            $report['output'] = $result['output'];
        }

        return $report;
    }
}
