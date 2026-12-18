<?php

/** The command. Included by run.php, which provides test(), same() and OPERATION. */

declare(strict_types=1);

use Vayno\Integration\Cli\Application;

$home = sys_get_temp_dir() . '/vayno-cli-' . bin2hex(random_bytes(4));
putenv("VAYNO_CONFIG_DIR={$home}");
putenv('VAYNO_KEY');
putenv('VAYNO_URL');
putenv('VAYNO_WEBHOOK_SECRET');
putenv('VAYNO_LANG=en');

const LIVE_KEY = 'vk_live_bbbbbbbbbbbbbbbbbbbbbbbb';

/** @return array{code:int,out:string,err:string,calls:list<array>} */
function vayno(array $argv, array $answers = [], string $typed = '', bool $yes = false): array
{
    $out = [];
    $err = [];
    $calls = [];
    $app = new Application(
        static function (string $line) use (&$out): void {
            $out[] = $line;
        },
        static function (string $line) use (&$err): void {
            $err[] = $line;
        },
        static fn () => $typed,
        static fn () => $yes,
        static function (string $method, string $url, array $headers, ?string $body) use (&$answers, &$calls): array {
            $calls[] = compact('method', 'url', 'headers', 'body');
            $next = array_shift($answers) ?? throw new RuntimeException('one request too many');

            return ['status' => $next[0], 'body' => json_encode($next[1])];
        },
    );
    $code = $app->run($argv);

    return ['code' => $code, 'out' => implode("\n", $out), 'err' => implode("\n", $err), 'calls' => $calls];
}

test('cli: without a key nothing is sent', static function (): void {
    $run = vayno(['ping']);
    same([1, 0], [$run['code'], count($run['calls'])]);
    same(true, str_contains($run['err'], 'vayno login'));
});

test('cli: a key is never taken as an argument', static function (): void {
    same(1, vayno(['login', KEY])['code']);
    same(false, is_file(getenv('VAYNO_CONFIG_DIR') . '/config.json'));
});

test('cli: login stores a key that works, whoami never prints it whole, logout forgets it', static function (): void {
    $login = vayno(['login'], [[200, ['data' => []]]], typed: KEY);
    same(0, $login['code']);
    same(false, str_contains($login['out'], KEY));
    if (PHP_OS_FAMILY !== 'Windows') {
        same(0600, fileperms(getenv('VAYNO_CONFIG_DIR') . '/config.json') & 0777);
    }
    $who = vayno(['whoami']);
    same([0, false], [$who['code'], str_contains($who['out'], KEY)]);
    same(0, vayno(['logout'])['code']);
    same(1, vayno(['whoami'])['code']);
});

test('cli: send, with exit codes by status', static function (): void {
    putenv('VAYNO_KEY=' . KEY);
    foreach (['succeeded' => 0, 'failed' => 2, 'unknown' => 3, 'processing' => 3] as $status => $code) {
        $run = vayno(['send', 'payment.create', '-d', '{"amount":5,"meta":{}}', '-k', 'order-0001'], [[202, ['status' => $status] + OPERATION]]);
        same($code, $run['code']);
    }
    same('{"capability":"payment.create","input":{"amount":5,"meta":{}}}', $run['calls'][0]['body']);
});

test('cli: a live key acts only with --live and --key', static function (): void {
    putenv('VAYNO_KEY=' . LIVE_KEY);
    same([1, 0], [vayno(['send', 'a.b'])['code'], count(vayno(['send', 'a.b'])['calls'])]);
    same(1, vayno(['send', 'a.b', '--live'])['code']);
    same(1, vayno(['ping'])['code']);
    same(1, vayno(['rotate-webhook-secret'], yes: true)['code']);
    same(0, vayno(['send', 'a.b', '--live', '--key', 'order-0002'], [[202, OPERATION]])['code']);
    putenv('VAYNO_KEY=' . KEY);
});

test('cli: rotating the secret asks first', static function (): void {
    same([1, 0], [vayno(['rotate-webhook-secret'])['code'], count(vayno(['rotate-webhook-secret'])['calls'])]);
    same(true, str_contains(vayno(['rotate-webhook-secret'], [[201, ['secret' => 'whsec_new']]], yes: true)['out'], 'whsec_new'));
});

test('cli: list, connections, doctor, help in French', static function (): void {
    same(true, str_contains(vayno(['operations', '--status=unknown', '--limit', '5'], [[200, ['data' => [OPERATION], 'has_more' => false]]])['out'], 'op-1'));
    same(1, vayno(['operations', '--limit', '500'])['code']);
    same(true, str_contains(vayno(['connections'], [[200, ['data' => [['id' => 'c1', 'capability' => 'sandbox.ping', 'status' => 'active', 'default' => true]]]]])['out'], '* sandbox.ping'));
    same(0, vayno(['doctor'], [[200, ['ok' => true]], [200, ['data' => []]]])['code']);
    same(true, str_contains(vayno(['--help', '--lang', 'fr'])['out'], 'Créer une opération'));
    same(1, vayno(['nonsense'])['code']);
    same(1, vayno(['get', 'op-1', '--nonsense'])['code']);
});

test('cli: trigger only posts to this machine', static function (): void {
    same(1, vayno(['trigger', 'https://example.com/hook'])['code']);
});

test('cli: listen accepts a signed notification from trigger and refuses another secret', static function (): void {
    $secret = 'whsec_local_probe';
    $server = proc_open(
        [PHP_BINARY, __DIR__ . '/../bin/vayno', 'listen', '--port', '4299'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['VAYNO_WEBHOOK_SECRET' => $secret, 'VAYNO_LANG' => 'en'] + getenv(),
    );
    try {
        same(true, str_contains((string) fgets($pipes[1]), 'Listening on http://127.0.0.1:4299'));
        putenv("VAYNO_WEBHOOK_SECRET={$secret}");
        same(0, vayno(['trigger', 'http://127.0.0.1:4299/hook', '--type', 'operation.failed'])['code']);
        same(true, str_contains((string) fgets($pipes[1]), 'operation.failed'));
        putenv('VAYNO_WEBHOOK_SECRET=whsec_wrong');
        same(1, vayno(['trigger', 'http://127.0.0.1:4299/hook'])['code']);
        same(true, str_contains((string) fgets($pipes[2]), 'Rejected'));
    } finally {
        proc_terminate($server);
        putenv('VAYNO_WEBHOOK_SECRET');
    }
});
