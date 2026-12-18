<?php

/** Private execution. Included by run.php, which provides test(), same(), raised() and client(). */

declare(strict_types=1);

use Vayno\Integration\Client;
use Vayno\Integration\Engine\GuardedTransport;
use Vayno\Integration\Engine\GuardException;
use Vayno\Integration\Engine\Js;
use Vayno\Integration\Engine\Runner;
use Vayno\Integration\PrivateExecution;
use Vayno\Integration\VaynoException;

/** Object keys in one order, so that only the content is compared. */
function canonical(mixed $value): mixed
{
    if (is_array($value)) {
        return array_map(canonical(...), $value);
    }
    if (!$value instanceof stdClass) {
        return $value;
    }
    $map = (array) $value;
    ksort($map);

    return (object) array_map(canonical(...), $map);
}

$shared = json_decode(file_get_contents((is_dir(__DIR__ . '/conformance') ? __DIR__ . '/conformance/' : __DIR__ . '/../../conformance/') . 'engine.json'), false, flags: JSON_THROW_ON_ERROR);
foreach ($shared->cases as $case) {
    test("engine: {$case->name}", static function () use ($case, $shared): void {
        $answers = $case->responses;
        $requests = [];
        $result = Runner::run(
            $case->spec,
            $case->input,
            (array) $case->credentials,
            $case->operationId,
            $case->inputSchema,
            $case->outputSchema,
            static function (string $method, string $url, array $headers, ?string $body) use (&$answers, &$requests): array {
                $requests[] = (object) ['method' => $method, 'url' => $url, 'headers' => (object) $headers, 'body' => $body];
                $next = array_shift($answers);
                if ($next === null || isset($next->error)) {
                    throw new GuardException('no answer');
                }

                return ['status' => $next->status, 'body' => $next->body];
            },
            new DateTimeImmutable($shared->now),
        );
        same(
            Js::json(canonical($case->expected)),
            Js::json(canonical((object) ['requests' => $requests, 'result' => (object) $result])),
        );
    });
}

test('engine: a service account signs its assertion (jwt_bearer)', static function (): void {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    openssl_pkey_export($key, $pem);
    $spec = json_decode('{"base_url":{"live":"https://api.a.example.com"},"credential_fields":[{"name":"email","secret":false},{"name":"key","secret":true}],
        "auth":{"type":"jwt_bearer","token_url":{"live":"https://api.a.example.com/token"},"issuer":"email","private_key":"key","scope":"pay"},
        "request":{"method":"POST","path":"/p","format":"json","body":{"a":{"const":1}}},"response":{"format":"json","success":{"status":[200]}},"timeout_ms":2000}');
    $schema = (object) ['type' => 'object', 'properties' => new stdClass()];
    $sent = [];
    $result = Runner::run($spec, new stdClass(), ['email' => 'svc@x.example', 'key' => str_replace("\n", '\n', $pem)], 'op', $schema, $schema,
        static function (string $method, string $url, array $headers, ?string $body) use (&$sent): array {
            $sent[] = compact('url', 'headers', 'body');

            return ['status' => 200, 'body' => '{"access_token":"T-1"}'];
        }, new DateTimeImmutable('2026-12-01T00:00:00Z'));
    same('succeeded', $result['status']);
    parse_str($sent[0]['body'], $form);
    [$head, $claims, $signature] = explode('.', $form['assertion']);
    $decode = static fn (string $s) => base64_decode(strtr($s, '-_', '+/'));
    same('{"alg":"RS256","typ":"JWT"}', $decode($head));
    same('{"iss":"svc@x.example","aud":"https://api.a.example.com/token","scope":"pay","iat":1796083200,"exp":1796083800}', $decode($claims));
    same(1, openssl_verify("{$head}.{$claims}", $decode($signature), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256));
    same('Bearer T-1', $sent[1]['headers']['Authorization']);
});

/** What VAYNO answers to a private connection, and a provider. */
function privateRun(array $over = [], ?array $provider = null, array $results = [[200, OPERATION]], ?PrivateExecution $execution = null): array
{
    $case = json_decode(file_get_contents((is_dir(__DIR__ . '/conformance') ? __DIR__ . '/conformance/' : __DIR__ . '/../../conformance/') . 'engine.json'), false)->cases[0];
    $local = [
        'ticket' => 'vt_' . str_repeat('x', 43), 'engine' => 1, 'operation_id' => 'op-1', 'spec' => $case->spec,
        'input' => $case->input, 'input_schema' => $case->inputSchema, 'output_schema' => $case->outputSchema,
        'hosts' => ['api.a.example.com'],
    ] + [];
    $local = array_replace($local, $over);
    $called = [];
    $execution ??= new PrivateExecution(
        ['payment.create' => (array) $case->credentials],
        ['api.a.example.com'],
        static function (string $method, string $url, array $headers, ?string $body) use (&$called, $provider): array {
            $called[] = compact('method', 'url', 'headers', 'body');
            if ($provider === null) {
                return ['status' => 201, 'body' => '{"data":{"id":"p1","tx":"T1"}}'];
            }

            return ['status' => $provider[0], 'body' => $provider[1]];
        },
    );
    $calls = [];
    $answers = [[202, ['id' => 'op-1', 'status' => 'processing', 'capability' => 'payment.create', 'local' => $local]], ...$results];
    $client = new Client(
        apiKey: 'vk_live_' . str_repeat('a', 30),
        baseUrl: 'https://api.example.test',
        transport: static function (string $method, string $url, array $headers, ?string $body) use (&$answers, &$calls): array {
            $calls[] = compact('method', 'url', 'headers', 'body');
            $next = array_shift($answers) ?? throw new RuntimeException('one request too many');

            return ['status' => $next[0], 'body' => json_encode($next[1])];
        },
        sleeper: static fn () => null,
        private: $execution,
    );
    $operation = null;
    $error = null;
    try {
        $operation = $client->createOperation('payment.create', ['amount' => 1], 'order-0001');
    } catch (VaynoException $e) {
        $error = $e;
    }

    return compact('operation', 'error', 'called', 'calls');
}

test('private: calls the provider and reports only the mapped result', static function (): void {
    $run = privateRun();
    same(null, $run['error']);
    same(1, count($run['called']));
    same('Bearer secret-token-A', $run['called'][0]['headers']['Authorization']);
    $report = $run['calls'][1];
    same('https://api.example.test/v1/operations/op-1/result', $report['url']);
    same('vt_' . str_repeat('x', 43), $report['headers']['X-Vayno-Ticket']);
    same('{"status":"succeeded","provider_reference":"T1","output":{"payment_id":"p1"}}', $report['body']);
    foreach ($run['calls'] as $call) {
        same(false, str_contains(serialize($call), 'secret-token-A'));
    }
});

test('private: a timeout or a 5xx is reported unknown, and nothing is sent twice', static function (): void {
    $run = privateRun(provider: [502, 'x']);
    same('{"status":"unknown","error":{"code":"outcome_unknown","message":"HTTP 502"}}', $run['calls'][1]['body']);
    same(1, count($run['called']));
});

test('private: a host outside allowHosts sends nothing', static function (): void {
    $run = privateRun(['hosts' => ['api.evil.example.com']]);
    same('host_not_allowed', $run['error']->errorCode);
    same([0, 1], [count($run['called']), count($run['calls'])]);
});

test('private: another engine version sends nothing', static function (): void {
    $run = privateRun(['engine' => 2]);
    same(['engine_mismatch', 0], [$run['error']->errorCode, count($run['called'])]);
});

test('private: without secrets nothing is sent', static function (): void {
    $run = privateRun(execution: new PrivateExecution([], ['api.a.example.com']));
    same('private_not_configured', $run['error']->errorCode);
});

test('private: a spent ticket returns the recorded operation', static function (): void {
    $run = privateRun(results: [[409, ['error' => ['code' => 'ticket_rejected', 'message' => 'used']]], [200, OPERATION]]);
    same(['succeeded', 1], [$run['operation']->status, count($run['called'])]);
});

test('private: a lost report is retried, the provider is not', static function (): void {
    $run = privateRun(results: [[500, ''], [200, OPERATION]]);
    same(['succeeded', 1, 3], [$run['operation']->status, count($run['called']), count($run['calls'])]);
});

test('private: secrets never show in a dump', static function (): void {
    ob_start();
    var_dump(new PrivateExecution(['a.b' => ['token' => 'very-secret']], ['api.a.example.com']));
    same(false, str_contains((string) ob_get_clean(), 'very-secret'));
});

test('guard: only public addresses', static function (): void {
    foreach (['127.0.0.1', '10.0.0.5', '172.16.0.1', '172.31.255.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', '::', 'fd00::1', 'fe80::1', '::ffff:10.0.0.1'] as $a) {
        same("{$a} private", "{$a} " . (GuardedTransport::isPublicAddress($a) ? 'public' : 'private'));
    }
    foreach (['8.8.8.8', '1.1.1.1', '172.32.0.1', '2606:4700::1111'] as $a) {
        same(true, GuardedTransport::isPublicAddress($a));
    }
});

test('guard: hosts outside the list, http, ports, credentials and internal names are refused', static function (): void {
    $net = new GuardedTransport(['api.a.example.com'], static fn () => ['8.8.8.8', '10.0.0.1']);
    foreach ([
        'https://other.example.com/x', 'http://api.a.example.com/x', 'https://api.a.example.com:8443/x',
        'https://u:p@api.a.example.com/x', 'https://api.a.example.com/x',
    ] as $url) {
        raised(GuardException::class, static fn () => $net('GET', $url, [], null, 1000));
    }
    foreach (['*.example.com', '127.0.0.1', 'a b'] as $bad) {
        raised(GuardException::class, static fn () => new GuardedTransport([$bad]));
    }
});
