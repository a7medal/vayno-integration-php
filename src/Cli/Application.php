<?php

declare(strict_types=1);

namespace Vayno\Integration\Cli;

use Vayno\Integration\Client;
use Vayno\Integration\CurlTransport;
use Vayno\Integration\Operation;
use Vayno\Integration\SignatureException;
use Vayno\Integration\VaynoException;
use Vayno\Integration\Webhook;

/**
 * The `vayno` command, the same as the Node one. Exit codes, for scripts: 0 done, 1 error or
 * wrong usage, 2 the operation failed, 3 its outcome is unknown or still processing (do not send
 * it again).
 */
final class Application
{
    private bool $french = false;

    /**
     * @param callable(string):void $out
     * @param callable(string):void $err
     * @param callable(string):string $secret Asks for a secret without showing it.
     * @param callable(string):bool $confirm False when nobody can answer.
     * @param callable|null $transport Tests only.
     * @param callable(int):void|null $listening Called once `listen` is ready, with its port.
     */
    public function __construct(
        private $out,
        private $err,
        private $secret,
        private $confirm,
        private $transport = null,
        private $listening = null,
    ) {
    }

    /** @param list<string> $argv Without the program name. */
    public function run(array $argv): int
    {
        $all = implode(' ', $argv);
        $language = (string) (getenv('VAYNO_LANG') ?: getenv('LANG'));
        $this->french = preg_match('/--lang[= ]fr\b/', $all) === 1
            || (preg_match('/--lang[= ]en\b/', $all) !== 1 && stripos($language, 'fr') === 0);
        try {
            [$options, $positionals] = $this->parse($argv);

            return $this->command($options, $positionals);
        } catch (UsageException $e) {
            ($this->err)($e->getMessage());
            ($this->err)($this->say('Aide : vayno --help', 'Help: vayno --help'));
        } catch (VaynoException $e) {
            ($this->err)($e->errorCode . ($e->field ? " ({$e->field})" : '') . ": {$e->getMessage()}");
            if ($e->requestId) {
                ($this->err)("request_id {$e->requestId}");
            }
        } catch (\Throwable $e) {
            ($this->err)($e->getMessage());
        }

        return 1;
    }

    private function say(string $french, string $english): string
    {
        return $this->french ? $french : $english;
    }

    /** @return array{0:array<string,string|bool>,1:list<string>} */
    private function parse(array $argv): array
    {
        $values = ['data', 'file', 'key', 'reference', 'connection', 'message', 'id', 'port', 'type', 'url', 'lang', 'status', 'limit'];
        $flags = ['watch', 'live', 'json', 'help', 'version'];
        $short = ['d' => 'data', 'f' => 'file', 'k' => 'key', 'r' => 'reference', 'c' => 'connection', 'h' => 'help', 'v' => 'version'];
        $options = [];
        $positionals = [];
        for ($i = 0; $i < count($argv); $i++) {
            $arg = $argv[$i];
            if (!str_starts_with($arg, '-') || $arg === '-') {
                $positionals[] = $arg;
                continue;
            }
            [$name, $value] = explode('=', $arg, 2) + [1 => null];
            $name = str_starts_with($name, '--') ? substr($name, 2) : ($short[substr($name, 1)] ?? $name);
            if (in_array($name, $flags, true)) {
                $options[$name] = true;
            } elseif (in_array($name, $values, true)) {
                $value ??= $argv[++$i] ?? throw new UsageException($this->say("Il manque la valeur de {$arg}.", "Missing value for {$arg}."));
                $options[$name] = $value;
            } else {
                throw new UsageException($this->say("Option inconnue : {$arg}", "Unknown option: {$arg}"));
            }
        }

        return [$options, $positionals];
    }

    private function command(array $options, array $positionals): int
    {
        [$command, $argument] = $positionals + [null, null];
        if (isset($options['version'])) {
            ($this->out)(Client::VERSION);

            return 0;
        }
        if (isset($options['help']) || $command === null || $command === 'help') {
            ($this->out)($this->help());

            return $command !== null || isset($options['help']) ? 0 : 1;
        }
        if (count($positionals) > 2) {
            throw new UsageException($this->say("Argument en trop : {$positionals[2]}", "Unexpected argument: {$positionals[2]}"));
        }
        $need = fn (string $name) => $argument ?? throw new UsageException($this->say("Il manque {$name}.", "Missing {$name}."));
        $url = $options['url'] ?? null;
        $json = isset($options['json']);
        // A live key moves real money: never act with it by accident.
        $guardLive = function (Client $vayno) use ($options): void {
            if ($vayno->mode === 'live' && !isset($options['live'])) {
                throw new UsageException($this->say('Clé de production : ajoutez --live pour confirmer.', 'This is a live key: add --live to confirm.'));
            }
        };

        switch ($command) {
            case 'login':
                if ($argument !== null) {
                    throw new UsageException($this->say(
                        'La clé ne se passe pas en argument : elle resterait dans l’historique.',
                        'Do not pass the key as an argument: it would stay in your shell history.',
                    ));
                }
                $apiKey = trim(($this->secret)($this->say('Clé VAYNO (saisie masquée) : ', 'VAYNO key (hidden): ')));
                $baseUrl = $url ?? (getenv('VAYNO_URL') ?: null);
                $vayno = $this->newClient($apiKey, $baseUrl);
                $vayno->listConnections();
                Config::write(['apiKey' => $apiKey] + ($baseUrl ? ['baseUrl' => $vayno->baseUrl] : []));
                ($this->out)($this->say("Clé {$vayno->mode} enregistrée dans ", "{$vayno->mode} key stored in ") . Config::file());
                if ($vayno->mode === 'live') {
                    ($this->out)($this->say('Attention : une clé de production est maintenant sur ce disque.', 'Warning: a live key is now stored on this disk.'));
                }

                return 0;

            case 'logout':
                ($this->out)(Config::clear() ? $this->say('Clé oubliée.', 'Key forgotten.') : $this->say('Aucune clé enregistrée.', 'No stored key.'));

                return 0;

            case 'whoami':
                $vayno = $this->client($url);
                $found = Config::resolve();
                ($this->out)("mode  {$vayno->mode}");
                ($this->out)('key   ' . Config::mask($found['apiKey']) . '  (' . ($found['from'] === 'env' ? 'VAYNO_KEY' : Config::file()) . ')');
                ($this->out)("url   {$vayno->baseUrl}");

                return 0;

            case 'doctor':
                return $this->doctor($url);

            case 'ping':
                $vayno = $this->client($url);
                if ($vayno->mode !== 'test') {
                    throw new UsageException($this->say('« ping » ne fonctionne qu’avec une clé de test.', '"ping" only works with a test key.'));
                }
                $operation = $vayno->createOperation(
                    'sandbox.ping',
                    ['message' => $options['message'] ?? 'hello'],
                    $options['key'] ?? 'cli-ping-' . self::uuid(),
                    $options['reference'] ?? null,
                );

                return $this->print($operation, $json);

            case 'send':
                $capability = $need('<capability>');
                $vayno = $this->client($url);
                $guardLive($vayno);
                // In production the key must be yours: it is what prevents a second payment.
                if ($vayno->mode === 'live' && !isset($options['key'])) {
                    throw new UsageException($this->say(
                        'En production, donnez --key (par exemple le numéro de commande).',
                        'In live mode, give --key (for example the order id).',
                    ));
                }
                $key = $options['key'] ?? 'cli-' . self::uuid();
                if (!isset($options['key']) && !$json) {
                    ($this->out)("Idempotency-Key  {$key}");
                }
                $operation = $vayno->createOperation(
                    $capability,
                    $this->object($options),
                    $key,
                    $options['reference'] ?? null,
                    $options['connection'] ?? null,
                );
                if (isset($options['watch']) && $operation->status === 'processing') {
                    $operation = $vayno->waitForOperation($operation->id);
                }

                return $this->print($operation, $json);

            case 'get':
                $id = $need('<id>');
                $vayno = $this->client($url);

                return $this->print(isset($options['watch']) ? $vayno->waitForOperation($id) : $vayno->retrieveOperation($id), $json);

            case 'operations':
                $limit = $options['limit'] ?? null;
                if ($limit !== null && (!ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 100)) {
                    throw new UsageException($this->say('--limit : de 1 à 100.', '--limit: 1 to 100.'));
                }
                $page = $this->client($url)->listOperations(
                    status: $options['status'] ?? null,
                    reference: $options['reference'] ?? null,
                    limit: $limit === null ? null : (int) $limit,
                );
                if ($json) {
                    $this->json(['data' => array_map(self::fields(...), $page['data']), 'has_more' => $page['hasMore']]);
                } elseif ($page['data'] === []) {
                    ($this->out)($this->say('Aucune opération.', 'No operation.'));
                } else {
                    foreach ($page['data'] as $op) {
                        ($this->out)(sprintf('%-10s %-22s %s%s', $op->status, $op->capability, $op->id, $op->reference ? "  {$op->reference}" : ''));
                    }
                    if ($page['hasMore']) {
                        ($this->out)($this->say('D’autres opérations existent : augmentez --limit.', 'There are more: raise --limit.'));
                    }
                }

                return 0;

            case 'connections':
                $list = $this->client($url)->listConnections();
                if ($json) {
                    $this->json($list);
                } elseif ($list === []) {
                    ($this->out)($this->say('Aucune connexion dans cet environnement.', 'No connection in this environment.'));
                } else {
                    foreach ($list as $c) {
                        ($this->out)(sprintf('%s %-22s %-9s %s', ($c['default'] ?? false) ? '*' : ' ', $c['capability'], $c['status'], $c['id']));
                    }
                }

                return 0;

            case 'event':
                $type = $need('<type>');
                $vayno = $this->client($url);
                $guardLive($vayno);
                $sent = $vayno->sendEvent($options['id'] ?? 'cli-' . self::uuid(), $type, $this->object($options));
                if ($json) {
                    ($this->out)(json_encode($sent));
                } else {
                    ($this->out)(($sent['duplicate'] ? $this->say('déjà reçu', 'already received') : $this->say('accepté', 'accepted')) . "  {$sent['id']}");
                }

                return 0;

            case 'rotate-webhook-secret':
                $vayno = $this->client($url);
                $guardLive($vayno);
                if (!($this->confirm)($this->say(
                    'L’ancien secret cesse de fonctionner immédiatement. Continuer ? (o/N) ',
                    'The old secret stops working at once. Continue? (y/N) ',
                ))) {
                    ($this->out)($this->say('Annulé.', 'Cancelled.'));

                    return 1;
                }
                $secret = $vayno->rotateWebhookSecret();
                ($this->out)($this->say('Nouveau secret, affiché une seule fois :', 'New secret, shown once:'));
                ($this->out)($secret);

                return 0;

            case 'listen':
                return $this->listen($options['port'] ?? '4242', $json);

            case 'trigger':
                return $this->trigger($need('<url>'), $options['type'] ?? 'operation.succeeded');

            default:
                throw new UsageException($this->say("Commande inconnue : {$command}", "Unknown command: {$command}"));
        }
    }

    private function newClient(string $apiKey, ?string $baseUrl): Client
    {
        return new Client($apiKey, $baseUrl, transport: $this->transport);
    }

    private function client(?string $url): Client
    {
        $found = Config::resolve();
        if (($found['apiKey'] ?? '') === '') {
            throw new UsageException($this->say('Aucune clé. Lancez « vayno login » ou définissez VAYNO_KEY.', 'No key. Run "vayno login" or set VAYNO_KEY.'));
        }

        return $this->newClient($found['apiKey'], $url ?? $found['baseUrl']);
    }

    private function doctor(?string $url): int
    {
        $found = Config::resolve();
        if (($found['apiKey'] ?? '') === '') {
            ($this->out)('ERROR  ' . $this->say('aucune clé (vayno login)', 'no key (vayno login)'));
            ($this->out)('url    ' . ($url ?? $found['baseUrl'] ?? Client::DEFAULT_BASE_URL));

            return 1;
        }
        $vayno = $this->client($url);
        $check = function (string $label, callable $work): bool {
            try {
                ($this->out)("ok     {$label}" . $work());

                return true;
            } catch (\Throwable $e) {
                ($this->out)("ERROR  {$label}: {$e->getMessage()}");

                return false;
            }
        };
        $service = $check("service {$vayno->baseUrl}", static function () use ($vayno): string {
            $vayno->health();

            return '';
        });
        $key = $service && $check($this->say("clé {$vayno->mode}", "{$vayno->mode} key"), function () use ($vayno): string {
            $count = count($vayno->listConnections());

            return $this->say(" · {$count} connexion(s)", " · {$count} connection(s)");
        });

        return $key ? 0 : 1;
    }

    private function webhookSecret(): string
    {
        $secret = getenv('VAYNO_WEBHOOK_SECRET')
            ?: trim(($this->secret)($this->say('Secret de signature (masqué) : ', 'Signing secret (hidden): ')));
        if ($secret === '') {
            throw new UsageException($this->say('Un secret de signature est nécessaire.', 'A signing secret is required.'));
        }

        return $secret;
    }

    /** Receives notifications on this machine only, one at a time, until it is stopped. */
    private function listen(string $port, bool $json): int
    {
        if (!ctype_digit($port) || (int) $port > 65535) {
            throw new UsageException('--port');
        }
        $secret = $this->webhookSecret();
        $server = @stream_socket_server("tcp://127.0.0.1:{$port}", $code, $message);
        if ($server === false) {
            throw new \RuntimeException($message ?: "port {$port}");
        }
        $used = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        ($this->out)($this->say("En écoute sur http://127.0.0.1:{$used} (Ctrl+C pour arrêter)", "Listening on http://127.0.0.1:{$used} (Ctrl+C to stop)"));
        if ($this->listening !== null) {
            ($this->listening)($used);
        }
        while (true) {
            $connection = @stream_socket_accept($server, -1);
            if ($connection === false) {
                continue;
            }
            stream_set_timeout($connection, 10);
            $this->receive($connection, $secret, $json);
            fclose($connection);
        }
    }

    /** @param resource $connection */
    private function receive($connection, string $secret, bool $json): void
    {
        $answer = static fn (string $status) => fwrite($connection, "HTTP/1.1 {$status}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        $method = strtok((string) fgets($connection, 8192), ' ');
        $length = 0;
        $signature = null;
        for ($lines = 0; $lines < 100 && ($line = fgets($connection, 8192)) !== false && trim($line) !== ''; $lines++) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            match (strtolower($name)) {
                'content-length' => $length = (int) trim($value),
                'vayno-signature' => $signature = trim($value),
                default => null,
            };
        }
        if ($method !== 'POST') {
            $answer('405 Method Not Allowed');

            return;
        }
        if ($length < 0 || $length > 262_144) {
            $answer('413 Payload Too Large');

            return;
        }
        $body = $length > 0 ? (string) stream_get_contents($connection, $length) : '';
        try {
            $event = Webhook::verify($body, $signature, $secret);
        } catch (SignatureException $e) {
            $answer('400 Bad Request');
            ($this->err)($this->say('Refusée', 'Rejected') . ": {$e->getMessage()}");

            return;
        }
        $answer('204 No Content');
        ($this->out)($json
            ? json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : gmdate('Y-m-d\TH:i:s\Z') . "  {$event['type']}  " . ($event['data']['id'] ?? '') . '  ' . ($event['data']['reference'] ?? ''));
    }

    private function trigger(string $target, string $type): int
    {
        $parts = parse_url($target);
        if (!isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            throw new UsageException($this->say('Adresse invalide.', 'Invalid address.'));
        }
        // A testing tool for your own machine, never a way to post to someone else.
        if (!in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true)) {
            throw new UsageException($this->say('Seules les adresses locales sont acceptées.', 'Only local addresses are accepted.'));
        }
        if (!preg_match('/^operation\.(succeeded|failed|unknown)$/D', $type)) {
            throw new UsageException('--type');
        }
        $secret = $this->webhookSecret();
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $body = json_encode([
            'id' => self::uuid(),
            'type' => $type,
            'created_at' => $now,
            'data' => [
                'id' => self::uuid(), 'capability' => 'payment.create', 'status' => substr($type, 10), 'provider' => 'example',
                'output' => $type === 'operation.succeeded' ? ['payment_id' => 'TEST-0001', 'state' => 'pending'] : null,
                'provider_reference' => null, 'reference' => 'test-trigger',
                'error' => $type === 'operation.failed' ? ['code' => 'provider_refused', 'message' => 'Test refusal'] : null,
                'created_at' => $now, 'completed_at' => $now,
            ],
        ], JSON_THROW_ON_ERROR);
        $response = (new CurlTransport())('POST', $target, [
            'Content-Type' => 'application/json', 'Vayno-Signature' => Webhook::sign($secret, $body),
        ], $body, 10_000);
        ($this->out)("{$type}  →  HTTP {$response['status']}");

        return $response['status'] >= 200 && $response['status'] < 300 ? 0 : 1;
    }

    /** The JSON object given by --data or --file. */
    private function object(array $options): array
    {
        if (isset($options['data'], $options['file'])) {
            throw new UsageException($this->say('Donnez --data ou --file, pas les deux.', 'Give --data or --file, not both.'));
        }
        $text = $options['data'] ?? '{}';
        if (isset($options['file'])) {
            $text = @file_get_contents($options['file']);
            if ($text === false) {
                throw new UsageException($this->say("Fichier illisible : {$options['file']}", "Cannot read {$options['file']}"));
            }
        }
        $value = json_decode(str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new UsageException($this->say('Le JSON est invalide. Sous PowerShell, préférez --file.', 'The JSON is invalid. In PowerShell, prefer --file.'));
        }
        if (!$value instanceof \stdClass) {
            throw new UsageException($this->say('Un objet JSON est attendu.', 'A JSON object is expected.'));
        }

        // Only the first level becomes an array: inside it {} and [] stay different.
        return (array) $value;
    }

    private static function fields(Operation $op): array
    {
        return [
            'id' => $op->id, 'capability' => $op->capability, 'status' => $op->status, 'provider' => $op->provider,
            'output' => $op->output, 'provider_reference' => $op->providerReference, 'reference' => $op->reference,
            'error' => $op->error, 'created_at' => $op->createdAt, 'completed_at' => $op->completedAt,
        ];
    }

    private function json(array $value): void
    {
        ($this->out)(json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function print(Operation $op, bool $json): int
    {
        if ($json) {
            $this->json(self::fields($op));
        } else {
            ($this->out)(strtoupper($op->status) . "  {$op->capability}  {$op->id}");
            if ($op->reference) {
                ($this->out)("  reference  {$op->reference}");
            }
            if ($op->output) {
                ($this->out)('  output     ' . json_encode($op->output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            if ($op->error) {
                ($this->out)("  error      {$op->error['code']}: {$op->error['message']}");
            }
            if ($op->status === 'unknown') {
                ($this->out)($this->say(
                    '  La demande est peut-être partie : vérifiez chez le fournisseur avant tout nouvel envoi.',
                    '  It may have been sent: check with the provider before sending anything again.',
                ));
            }
        }

        return $op->succeeded() ? 0 : ($op->failed() ? 2 : 3);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function help(): string
    {
        $v = Client::VERSION;

        return "vayno {$v} (PHP)  ·  VAYNO Integration\n\n"
            . $this->say('Usage', 'Usage') . ': vayno <' . $this->say('commande', 'command') . "> [options]\n\n"
            . '  login                     ' . $this->say('Enregistrer une clé (saisie masquée)', 'Store a key (hidden input)') . "\n"
            . '  logout                    ' . $this->say('Oublier la clé enregistrée', 'Forget the stored key') . "\n"
            . '  whoami                    ' . $this->say('Clé, environnement et adresse utilisés', 'Key, environment and address in use') . "\n"
            . '  doctor                    ' . $this->say('Vérifier le service, la clé et les connexions', 'Check the service, the key and connections') . "\n"
            . '  ping                      ' . $this->say('Premier appel de test, sans rien envoyer', 'First test call, nothing is sent') . "\n"
            . '  send <capability>         ' . $this->say('Créer une opération', 'Create an operation') . "\n"
            . '  get <id>                  ' . $this->say('Consulter une opération', 'Read an operation') . "\n"
            . '  operations                ' . $this->say('Dernières opérations (--status, --reference, --limit)', 'Latest operations (--status, --reference, --limit)') . "\n"
            . '  connections               ' . $this->say('Fournisseurs actifs', 'Active providers') . "\n"
            . '  event <type>              ' . $this->say('Signaler un événement de votre système', 'Report an event of your system') . "\n"
            . '  listen                    ' . $this->say('Recevoir des notifications sur cette machine', 'Receive notifications on this machine') . "\n"
            . '  trigger <url>             ' . $this->say('Envoyer une notification signée à votre code local', 'Send a signed notification to your local code') . "\n"
            . '  rotate-webhook-secret     ' . $this->say('Nouveau secret de signature', 'New signing secret') . "\n\n"
            . "Options\n"
            . '  -d, --data <json>         ' . $this->say('Données (ou -f fichier.json)', 'Data (or -f file.json)') . "\n"
            . "  -f, --file <path>\n"
            . '  -k, --key <id>            ' . $this->say('Clé d’idempotence (générée en test si absente)', 'Idempotency key (generated in test mode if absent)') . "\n"
            . "  -r, --reference <text>\n"
            . "  -c, --connection <id>\n"
            . '      --message <text>      ' . $this->say('Message de ping', 'Ping message') . "\n"
            . '      --watch               ' . $this->say('Attendre la fin de l’opération', 'Wait until the operation finishes') . "\n"
            . '      --live                ' . $this->say('Obligatoire pour agir avec une clé de production', 'Required to act with a live key') . "\n"
            . '      --port <n>            ' . $this->say('Port d’écoute (4242)', 'Listening port (4242)') . "\n"
            . "      --type <type>         operation.succeeded | operation.failed | operation.unknown\n"
            . '      --url <url>           ' . $this->say('Adresse du service', 'Service address') . "\n"
            . '      --json                ' . $this->say('Sortie JSON', 'JSON output') . "\n"
            . "      --lang <fr|en>\n  -h, --help\n  -v, --version\n\n"
            . $this->say('Variables', 'Environment') . ': VAYNO_KEY, VAYNO_URL, VAYNO_WEBHOOK_SECRET';
    }
}
