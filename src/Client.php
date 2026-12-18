<?php

declare(strict_types=1);

namespace Vayno\Integration;

/**
 * The server-side client of VAYNO Integration (/v1).
 */
final class Client
{
    public const VERSION = '0.2.0';
    public const DEFAULT_BASE_URL = 'https://api-integration.vayno-tech.com';

    /** `test` or `live`, from the key. */
    public readonly string $mode;
    public readonly string $baseUrl;

    private readonly string $key;
    private readonly string $webhookSecret;
    private readonly int $maxRetries;
    /** @var callable(string,string,array<string,string>,?string,int):array{status:int,body:string} */
    private $transport;
    /** @var callable(int):void */
    private $sleeper;

    /**
     * @param string|null $apiKey `vk_test_…` or `vk_live_…`; defaults to VAYNO_KEY.
     * @param string|null $baseUrl Defaults to VAYNO_URL, then the public service.
     * @param int $timeoutMs Per attempt. Providers may take up to 30 s.
     * @param int $maxRetries Extra attempts after a network error or a 5xx. Safe because of idempotency keys.
     */
    public function __construct(
        #[\SensitiveParameter] ?string $apiKey = null,
        ?string $baseUrl = null,
        private readonly int $timeoutMs = 40_000,
        int $maxRetries = 2,
        #[\SensitiveParameter] ?string $webhookSecret = null,
        ?callable $transport = null,
        ?callable $sleeper = null,
        /** Needed only for connections that run on your server. */
        private readonly ?PrivateExecution $private = null,
    ) {
        $apiKey ??= self::env('VAYNO_KEY');
        if (preg_match('/^vk_(test|live)_[A-Za-z0-9_-]{20,100}$/D', $apiKey ?? '', $match) !== 1) {
            throw new VaynoException('Give a VAYNO key (vk_test_… or vk_live_…) as apiKey or VAYNO_KEY', 'invalid_config');
        }
        $this->key = $apiKey;
        $this->mode = $match[1];
        $this->baseUrl = self::checkBaseUrl($baseUrl ?? self::env('VAYNO_URL') ?? self::DEFAULT_BASE_URL);
        $this->webhookSecret = $webhookSecret ?? self::env('VAYNO_WEBHOOK_SECRET') ?? '';
        $this->maxRetries = max(0, $maxRetries);
        $this->transport = $transport ?? new CurlTransport();
        $this->sleeper = $sleeper ?? static fn (int $ms) => usleep($ms * 1000);
    }

    /**
     * Runs a capability at the provider. The returned status may be `failed` or `unknown`
     * without any exception: always read it.
     *
     * @param array<string,mixed> $input
     * @param string $idempotencyKey 8 to 128 characters, stable for one business action (for example the order id).
     */
    public function createOperation(
        string $capability,
        array $input,
        string $idempotencyKey,
        ?string $reference = null,
        ?string $connectionId = null,
    ): Operation {
        $length = strlen($idempotencyKey);
        if ($length < 8 || $length > 128) {
            throw new VaynoException('idempotencyKey is required (8 to 128 characters), stable for one business action', 'invalid_input', 0, 'idempotencyKey');
        }
        $body = ['capability' => $capability, 'input' => (object) $input];
        if ($reference !== null) {
            $body['reference'] = $reference;
        }
        if ($connectionId !== null) {
            $body['connection_id'] = $connectionId;
        }
        $raw = '';
        $created = $this->request('POST', '/v1/operations', $body, ['Idempotency-Key' => $idempotencyKey], raw: $raw);
        if (isset($created['local'])) {
            // Read again keeping {} and [] apart: the definition and the input are used as they are.
            return $this->runLocal($created['id'], $capability, Engine\Value::parseJson($raw)->local);
        }

        return Operation::fromArray($created);
    }

    /** The ticket is single use: the provider is called at most once, from this server. */
    private function runLocal(string $id, string $capability, \stdClass $work): Operation
    {
        if ($this->private === null) {
            throw new VaynoException('This connection runs on your server: give Client a PrivateExecution (secrets and allowHosts)', 'private_not_configured');
        }
        // A web request the visitor closes must not stop between the provider call and its report.
        ignore_user_abort(true);
        $report = $this->private->run($capability, $work);
        for ($attempt = 0; ; $attempt++) {
            try {
                return Operation::fromArray($this->request(
                    'POST',
                    '/v1/operations/' . rawurlencode($id) . '/result',
                    $report,
                    ['X-Vayno-Ticket' => $work->ticket],
                    0,
                ));
            } catch (VaynoException $e) {
                // A lost answer: the result may already be recorded; the ticket would then be spent.
                if ($e->errorCode === 'ticket_rejected') {
                    return $this->retrieveOperation($id);
                }
                if ($attempt >= 2) {
                    throw $e;
                }
                ($this->sleeper)(250 * 2 ** $attempt);
            }
        }
    }

    public function retrieveOperation(string $id): Operation
    {
        return Operation::fromArray($this->request('GET', '/v1/operations/' . rawurlencode($id)));
    }

    /**
     * Newest first, in the environment of the key.
     *
     * @return array{data:list<Operation>,hasMore:bool}
     */
    public function listOperations(
        ?string $status = null,
        ?string $capability = null,
        ?string $reference = null,
        ?int $limit = null,
        ?string $startingAfter = null,
    ): array {
        $query = http_build_query(array_filter([
            'status' => $status,
            'capability' => $capability,
            'reference' => $reference,
            'limit' => $limit,
            'starting_after' => $startingAfter,
        ], static fn ($value) => $value !== null));
        $page = $this->request('GET', '/v1/operations' . ($query === '' ? '' : "?{$query}"));

        return [
            'data' => array_map(Operation::fromArray(...), $page['data'] ?? []),
            'hasMore' => (bool) ($page['has_more'] ?? false),
        ];
    }

    /** Reads until the operation leaves `processing`, or the time is up (then returns it as it is). */
    public function waitForOperation(string $id, int $timeoutMs = 60_000, int $intervalMs = 2_000): Operation
    {
        $deadline = hrtime(true) + $timeoutMs * 1_000_000;
        while (true) {
            $operation = $this->retrieveOperation($id);
            if ($operation->status !== 'processing' || hrtime(true) + $intervalMs * 1_000_000 > $deadline) {
                return $operation;
            }
            ($this->sleeper)($intervalMs);
        }
    }

    /**
     * The providers activated in the environment of the key.
     *
     * @return list<array<string,mixed>>
     */
    public function listConnections(): array
    {
        return $this->request('GET', '/v1/connections')['data'] ?? [];
    }

    /** Disables a provider and erases its stored credentials. */
    public function disableConnection(string $id): void
    {
        $this->request('DELETE', '/v1/connections/' . rawurlencode($id), retries: 0);
    }

    /**
     * Reports something that happened in your system, for the rules set in VAYNO.
     * Sending the same id twice is harmless.
     *
     * @param string $type Like `invoice.created`.
     * @param array<string,mixed> $data
     * @return array{id:string,duplicate:bool}
     */
    public function sendEvent(string $id, string $type, array $data, ?\DateTimeInterface $occurredAt = null): array
    {
        return $this->request('POST', '/v1/events', [
            'id' => $id,
            'type' => $type,
            'occurred_at' => ($occurredAt ?? new \DateTimeImmutable())->format('Y-m-d\TH:i:s.vP'),
            'data' => (object) $data,
        ]);
    }

    /**
     * Checks a notification received from VAYNO, with the secret given to this client.
     *
     * @return array<string,mixed>
     * @throws SignatureException
     */
    public function verifyWebhook(string $rawBody, ?string $signature, int $toleranceSeconds = 300): array
    {
        return Webhook::verify($rawBody, $signature, $this->webhookSecret, $toleranceSeconds);
    }

    /** A new signing secret, shown once. The previous one stops working immediately. */
    public function rotateWebhookSecret(): string
    {
        return (string) ($this->request('POST', '/v1/webhook-secret', retries: 0)['secret'] ?? '');
    }

    /** Whether the service answers. */
    public function health(): bool
    {
        return ($this->request('GET', '/v1/health')['ok'] ?? false) === true;
    }

    /** Keeps the key and the secret out of var_dump() and error reports. */
    public function __debugInfo(): array
    {
        return ['mode' => $this->mode, 'baseUrl' => $this->baseUrl];
    }

    /**
     * Every call here can be repeated safely: reads, or writes protected by a key or an id.
     *
     * @param array<string,mixed>|null $body
     * @param array<string,string> $headers
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, ?array $body = null, array $headers = [], ?int $retries = null, string &$raw = ''): array
    {
        $retries ??= $this->maxRetries;
        $headers = [
            'Authorization' => "Bearer {$this->key}",
            'User-Agent' => 'vayno-integration-php/' . self::VERSION,
            'Accept' => 'application/json',
        ] + $headers;
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }

        for ($attempt = 0; ; $attempt++) {
            try {
                $response = ($this->transport)($method, $this->baseUrl . $path, $headers, $payload, $this->timeoutMs);
            } catch (ConnectionException $cause) {
                if ($attempt < $retries) {
                    ($this->sleeper)(250 * 2 ** $attempt);
                    continue;
                }
                throw new ConnectionException("Could not reach VAYNO ({$cause->getMessage()})");
            }
            $status = $response['status'];
            $raw = $response['body'];
            if ($status >= 500 && $attempt < $retries) {
                ($this->sleeper)(250 * 2 ** $attempt);
                continue;
            }

            $data = $response['body'] === '' ? null : json_decode($response['body'], true);
            if ($status >= 200 && $status < 300) {
                if ($status === 204) {
                    return [];
                }
                if (!is_array($data)) {
                    throw new VaynoException('The answer is not JSON: check the base URL, and that the service is open', 'invalid_response', $status);
                }

                return $data;
            }
            $error = is_array($data) ? ($data['error'] ?? []) : [];
            throw new VaynoException(
                $error['message'] ?? "HTTP {$status}",
                $error['code'] ?? 'server_error',
                $status,
                $error['field'] ?? null,
                is_array($data) ? ($data['request_id'] ?? null) : null,
            );
        }
    }

    private static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** A local address is the only place plain http is accepted: the key travels with every call. */
    private static function checkBaseUrl(string $value): string
    {
        $parts = parse_url($value);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            throw new VaynoException("Invalid base URL: {$value}", 'invalid_config');
        }
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if ($scheme !== 'https' && !($local && $scheme === 'http')) {
            throw new VaynoException('The base URL must use https (http is accepted for localhost only)', 'invalid_config');
        }

        return rtrim($value, '/');
    }
}
