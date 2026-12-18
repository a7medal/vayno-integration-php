<?php

/** Tests without any dependency: `php tests/run.php`. Nothing is sent over the network. */

declare(strict_types=1);

use Vayno\Integration\Client;
use Vayno\Integration\ConnectionException;
use Vayno\Integration\SignatureException;
use Vayno\Integration\VaynoException;
use Vayno\Integration\Webhook;

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return true; // silenced with @
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Vayno\\Integration\\')) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen('Vayno\\Integration\\'))) . '.php';
    }
});

$failures = 0;
$count = 0;
function test(string $name, callable $body): void
{
    global $failures, $count;
    $count++;
    try {
        $body();
        echo "ok   {$name}\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL {$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";
    }
}
function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function raised(string $class, callable $body): Throwable
{
    try {
        $body();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw $e;
    }
    throw new RuntimeException("expected {$class}");
}

const KEY = 'vk_test_aaaaaaaaaaaaaaaaaaaaaaaa';
const OPERATION = [
    'id' => 'op-1', 'capability' => 'payment.create', 'status' => 'succeeded', 'provider' => 'x',
    'output' => ['state' => 'sent'], 'provider_reference' => 'P1', 'reference' => 'order-1', 'error' => null,
    'created_at' => '2026-12-01T10:00:00Z', 'completed_at' => null, 'added_later' => true,
];

/** A client whose answers are prepared; `$calls` records what would have been sent. */
function client(array $answers, ?array &$calls = null): Client
{
    $calls = [];

    return new Client(
        apiKey: KEY,
        baseUrl: 'https://api.example.test/',
        transport: static function (string $method, string $url, array $headers, ?string $body) use (&$answers, &$calls): array {
            $calls[] = compact('method', 'url', 'headers', 'body');
            $next = array_shift($answers) ?? throw new RuntimeException('one request too many');
            if ($next instanceof Throwable) {
                throw $next;
            }

            return ['status' => $next[0], 'body' => is_string($next[1]) ? $next[1] : json_encode($next[1])];
        },
        sleeper: static fn (int $ms) => null,
    );
}

$cases = json_decode(file_get_contents((is_dir(__DIR__ . '/conformance') ? __DIR__ . '/conformance/' : __DIR__ . '/../../conformance/') . 'cases.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($cases['webhooks'] as $case) {
    test("webhook: {$case['name']}", static function () use ($case): void {
        $verify = static fn () => Webhook::verify($case['body'], $case['signature'], $case['secret'], now: $case['now']);
        if ($case['valid']) {
            same('evt-1', $verify()['id']);
        } else {
            raised(SignatureException::class, $verify);
        }
    });
}

test('webhook: what sign() makes, verify() accepts', static function (): void {
    same(['id' => 'e'], Webhook::verify('{"id":"e"}', Webhook::sign('s3cret', '{"id":"e"}'), 's3cret'));
});

test('config: a key is required and checked', static function (): void {
    same('invalid_config', raised(VaynoException::class, static fn () => new Client(apiKey: 'nonsense'))->errorCode);
});

test('config: plain http is refused except on this machine', static function (): void {
    raised(VaynoException::class, static fn () => new Client(KEY, 'http://api.example.test'));
    raised(VaynoException::class, static fn () => new Client(KEY, 'http://localhost.example.test'));
    same('http://127.0.0.1:8790', (new Client(KEY, 'http://127.0.0.1:8790/'))->baseUrl);
});

test('config: the key never shows in a dump', static function (): void {
    ob_start();
    var_dump(new Client(KEY));
    same(false, str_contains((string) ob_get_clean(), KEY));
});

test('create: sends the key and reads the operation', static function (): void {
    $operation = client([[202, OPERATION]], $calls)
        ->createOperation('payment.create', ['amount' => 12750], 'order-0001', reference: 'order-1');
    same(true, $operation->succeeded());
    same('P1', $operation->providerReference);
    same('POST', $calls[0]['method']);
    same('https://api.example.test/v1/operations', $calls[0]['url']);
    same('order-0001', $calls[0]['headers']['Idempotency-Key']);
    same('Bearer ' . KEY, $calls[0]['headers']['Authorization']);
    same('{"capability":"payment.create","input":{"amount":12750},"reference":"order-1"}', $calls[0]['body']);
});

test('create: an empty input is an object, not a list', static function (): void {
    client([[202, OPERATION]], $calls)->createOperation('sandbox.ping', [], 'ping-0001');
    same('{"capability":"sandbox.ping","input":{}}', $calls[0]['body']);
});

test('create: an idempotency key is required, and nothing is sent without it', static function (): void {
    $client = client([], $calls);
    same('idempotencyKey', raised(VaynoException::class, static fn () => $client->createOperation('a.b', [], 'short'))->field);
    same([], $calls);
});

test('retry: a 5xx and a lost connection are retried with the same key', static function (): void {
    client([[503, ''], new ConnectionException('reset'), [202, OPERATION]], $calls)
        ->createOperation('payment.create', [], 'order-0002');
    same(3, count($calls));
    same(['order-0002'], array_values(array_unique(array_map(static fn ($c) => $c['headers']['Idempotency-Key'], $calls))));
});

test('retry: gives up after two extra attempts', static function (): void {
    $down = new ConnectionException('refused');
    $client = client([$down, $down, $down], $calls);
    raised(ConnectionException::class, static fn () => $client->createOperation('a.b', [], 'order-0003'));
    same(3, count($calls));
});

test('retry: a refusal is not retried and keeps its code', static function (): void {
    $client = client([[422, ['error' => ['code' => 'invalid_input', 'message' => 'bad', 'field' => 'input.amount'], 'request_id' => 'req-9']]], $calls);
    $error = raised(VaynoException::class, static fn () => $client->createOperation('a.b', [], 'order-0004'));
    same(['invalid_input', 422, 'input.amount', 'req-9'], [$error->errorCode, $error->status, $error->field, $error->requestId]);
    same(1, count($calls));
});

test('retry: an unknown operation is returned, never resent', static function (): void {
    $operation = client([[202, ['status' => 'unknown'] + OPERATION]], $calls)->createOperation('a.b', [], 'order-0005');
    same(true, $operation->pending());
    same(1, count($calls));
});

test('an answer that is not JSON is an error', static function (): void {
    $client = client([[200, '<html></html>']]);
    same('invalid_response', raised(VaynoException::class, static fn () => $client->retrieveOperation('op-1'))->errorCode);
});

test('list: builds the query and reads the page', static function (): void {
    $page = client([[200, ['data' => [OPERATION], 'has_more' => true]]], $calls)
        ->listOperations(status: 'unknown', limit: 50, startingAfter: 'op-0');
    same('https://api.example.test/v1/operations?status=unknown&limit=50&starting_after=op-0', $calls[0]['url']);
    same([true, 'op-1'], [$page['hasMore'], $page['data'][0]->id]);
});

test('retrieve: an id cannot leave its path', static function (): void {
    client([[200, OPERATION]], $calls)->retrieveOperation('../connections');
    same('https://api.example.test/v1/operations/..%2Fconnections', $calls[0]['url']);
});

test('wait: reads until the operation is finished', static function (): void {
    $operation = client([[200, ['status' => 'processing'] + OPERATION], [200, OPERATION]], $calls)->waitForOperation('op-1');
    same(['succeeded', 2], [$operation->status, count($calls)]);
});

test('connections: a 204 is an answer, and disabling is not retried', static function (): void {
    client([[204, '']], $calls)->disableConnection('c-1');
    same('DELETE', $calls[0]['method']);
    $client = client([[500, '']], $calls);
    raised(VaynoException::class, static fn () => $client->disableConnection('c-1'));
    same(1, count($calls));
});

test('events: dates and data are in the form the API reads', static function (): void {
    client([[202, ['id' => 'x', 'duplicate' => false]]], $calls)
        ->sendEvent('invoice-0001', 'invoice.created', [], new DateTimeImmutable('2026-12-01T10:00:00+00:00'));
    same('{"id":"invoice-0001","type":"invoice.created","occurred_at":"2026-12-01T10:00:00.000+00:00","data":{}}', $calls[0]['body']);
});

test('curl: the real transport against a local server', static function (): void {
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:8899', __DIR__ . '/server.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    try {
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', 8899); $i++) {
            usleep(100_000);
        }
        $send = new Vayno\Integration\CurlTransport();
        $url = 'http://127.0.0.1:8899';
        $echo = $send('POST', "{$url}/echo", ['Authorization' => 'Bearer x'], '{"a":1}', 5_000);
        same(['method' => 'POST', 'authorization' => 'Bearer x', 'body' => '{"a":1}'], json_decode($echo['body'], true));
        same(302, $send('GET', "{$url}/redirect", [], null, 5_000)['status']);
        raised(ConnectionException::class, static fn () => $send('GET', "{$url}/slow", [], null, 300));
        usleep(1_500_000);
        raised(ConnectionException::class, static fn () => $send('GET', 'http://127.0.0.1:1', [], null, 2_000));
    } finally {
        proc_terminate($server);
    }
});

require __DIR__ . '/private.php';
require __DIR__ . '/cli.php';

echo "\n{$count} tests, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
