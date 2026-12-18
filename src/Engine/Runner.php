<?php

declare(strict_types=1);

namespace Vayno\Integration\Engine;

/**
 * Runs a published definition once: build, authenticate, send, read, normalise. A port of
 * INTEGRATION-WORKER/src/connector.ts (live environment), checked against it by
 * packages/conformance/engine.json.
 *
 * Anything that does not prove the provider refused is 'unknown', and nothing is ever retried.
 */
final class Runner
{
    private const MASK = '••••';
    private const MAX_ANSWER = 256 * 1024;

    private \stdClass $steps;
    /** @var callable(string,string,array<string,string>,?string,int):array{status:int,body:string} */
    private $fetcher;
    private int $now;
    private string $nowIso;

    /** @param array<string,string> $credentials */
    private function __construct(
        private readonly \stdClass $spec,
        private readonly \stdClass $input,
        #[\SensitiveParameter] private readonly array $credentials,
        private readonly string $operationId,
        private readonly \stdClass $inputSchema,
        private readonly \stdClass $outputSchema,
        callable $fetcher,
        ?\DateTimeImmutable $now,
    ) {
        $this->fetcher = $fetcher;
        $this->steps = new \stdClass();
        $now = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'));
        $this->now = $now->getTimestamp();
        $this->nowIso = $now->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * @param array<string,string> $credentials
     * @return array{status:string,providerReference?:string,code?:string,message?:string,output?:\stdClass,pending?:bool}
     */
    public static function run(
        \stdClass $spec,
        \stdClass $input,
        #[\SensitiveParameter] array $credentials,
        string $operationId,
        \stdClass $inputSchema,
        \stdClass $outputSchema,
        callable $fetcher,
        ?\DateTimeImmutable $now = null,
    ): array {
        return (new self($spec, $input, $credentials, $operationId, $inputSchema, $outputSchema, $fetcher, $now))->execute();
    }

    private function execute(): array
    {
        $before = $this->runSteps();
        if ($before !== null) {
            return $before;
        }
        $spec = $this->spec;
        // What steps returned may be secret too (session tokens).
        $stepSecrets = Value::leaves($this->steps);
        try {
            $req = $this->buildRequest($spec->request, $spec->idempotency_header ?? null);
        } catch (\RuntimeException $e) {
            // Nothing reached the operation address.
            $reason = Js::cut($e->getMessage(), 120);

            return ['status' => 'failed', 'code' => 'not_sent', 'message' => $this->mask("The request was not sent: {$reason}", [], $this->credentials)];
        }
        $hidden = [...$req['derived'], ...$stepSecrets];
        $unknown = static fn (string $message) => ['status' => 'unknown', 'code' => 'outcome_unknown', 'message' => $message];

        try {
            $res = $this->send($req);
        } catch (\RuntimeException) {
            return $unknown('The provider did not answer');
        }
        $parsed = $this->parse($spec->response->format, substr($res['body'], 0, self::MAX_ANSWER));
        // Credentials the definition does not call secret are not hidden from what we read back.
        $secrets = $this->credentials;
        foreach ($spec->credential_fields as $field) {
            if (($field->secret ?? null) === false) {
                unset($secrets[$field->name]);
            }
        }
        $read = function (?string $path) use ($parsed, $hidden, $secrets): ?string {
            $v = $path ? Js::scalar(Value::path($parsed, $path)) : null;

            return $v === null ? null : $this->mask($v, $hidden, $secrets);
        };
        $rejected = static fn (?string $message, string $fallback) => [
            'status' => 'failed', 'code' => 'provider_rejected', 'message' => $message === null ? $fallback : Js::cut($message, 200),
        ];

        $status = $res['status'];
        $success = $spec->response->success;
        if (!in_array($status, $success->status, true)) {
            if ($status >= 400 && $status < 500 && $status !== 408) {
                return $rejected($read($spec->response->error_message ?? null), "HTTP {$status}");
            }

            return $unknown("HTTP {$status}");
        }
        if (!empty($success->path)) {
            $verdict = Js::scalar(Value::path($parsed, $success->path));
            if ($verdict === null) {
                return $unknown('The answer could not be understood');
            }
            if (!in_array($verdict, $success->equals, true)) {
                return $rejected(
                    $read($spec->response->error_message ?? null),
                    'Provider code ' . Js::cut($this->mask($verdict, $hidden, $this->credentials), 60),
                );
            }
        }

        $raw = $this->readOutput(
            $parsed,
            $spec->response->output ?? new \stdClass(),
            $this->outputSchema->properties ?? new \stdClass(),
            fn (string $t) => $this->mask($t, $hidden, $secrets),
        );
        // The provider accepted: a field we could not convert never turns that into a failure.
        [$output] = Schema::conform($this->outputSchema, $raw);
        $result = ['status' => 'succeeded', 'output' => $output];
        $reference = $read($spec->response->reference ?? null);
        if ($reference !== null) {
            $result['providerReference'] = $reference;
        }
        if (!empty($spec->status->wait) || !empty($spec->notify->wait)) {
            $result['pending'] = true;
        }

        return $result;
    }

    /** Null when every step succeeded; otherwise the result of the operation. */
    private function runSteps(): ?array
    {
        $spec = $this->spec;
        foreach ($spec->steps ?? [] as $step) {
            $stop = static fn (string $status, string $message) => [
                'status' => $status,
                'code' => $status === 'failed' ? 'step_failed' : 'outcome_unknown',
                'message' => "Step \"{$step->name}\": {$message}",
            ];
            $changes = $step->method !== 'GET';
            try {
                $req = $this->buildRequest((object) [
                    'method' => $step->method, 'path' => $step->path, 'format' => $step->format ?? $spec->request->format,
                    'headers' => $step->headers ?? null, 'query' => $step->query ?? null, 'body' => $step->body ?? null,
                ], null);
            } catch (\RuntimeException $e) {
                return $stop('failed', 'not sent: ' . $this->mask(Js::cut($e->getMessage(), 100), [], $this->credentials));
            }
            try {
                $res = $this->send($req);
            } catch (\RuntimeException) {
                return $stop($changes ? 'unknown' : 'failed', 'no answer');
            }
            $code = $res['status'];
            if (!in_array($code, $step->success, true)) {
                $refused = $code >= 400 && $code < 500 && $code !== 408;

                return $stop(!$refused && $changes ? 'unknown' : 'failed', "HTTP {$code}");
            }
            $parsed = $this->parse($step->format ?? $spec->response->format, substr($res['body'], 0, self::MAX_ANSWER));
            $values = new \stdClass();
            $this->steps->{$step->name} = $values;
            $absent = null;
            foreach ((array) ($step->outputs ?? []) as $name => $path) {
                $v = Js::scalar(Value::path($parsed, $path));
                if ($v !== null && $v !== '') {
                    $values->{$name} = $v;
                } else {
                    $absent ??= (string) $name;
                }
            }
            if ($absent !== null) {
                return $stop($changes ? 'unknown' : 'failed', "the answer has no \"{$absent}\"");
            }
        }

        return null;
    }

    private function send(array $req): array
    {
        return ($this->fetcher)($req['method'], $req['url'], $req['headers'], $req['body'], $this->spec->timeout_ms);
    }

    private function parse(string $format, string $text): mixed
    {
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        try {
            return $format === 'xml' ? Xml::parse(mb_scrub($text, 'UTF-8')) : Value::parseJson($text);
        } catch (\RuntimeException) {
            return null;
        }
    }

    private function valueOf(\stdClass $m, mixed $item = null): mixed
    {
        $read = function (string $from) use ($item): mixed {
            [$root, $path] = explode('.', $from, 2) + [1 => ''];

            return match ($root) {
                'input' => Value::path($this->input, $path),
                'item' => $path === '' ? $item : Value::path($item, $path),
                'credentials' => $this->credentials[$path] ?? null,
                // There is no provider reference before the operation is sent.
                'operation' => $path === 'provider_reference' ? null : $this->operationId,
                'step' => Value::path($this->steps, $path),
                default => $path === 'unix' ? $this->now : $this->nowIso,
            };
        };
        $value = $m->const ?? null;
        if (isset($m->template)) {
            $missing = false;
            $text = preg_replace_callback('/\{([^{}]*)\}/', static function (array $ref) use ($read, &$missing): string {
                $v = Js::scalar($read($ref[1]));
                if ($v === null || $v === '') {
                    $missing = true;
                }

                return $v ?? '';
            }, $m->template);
            // Nothing half filled is ever sent.
            $value = $missing ? null : $text;
        } elseif (isset($m->from)) {
            $value = $read($m->from);
        }
        if ($value === null || $value === '') {
            $value = $m->default ?? ($value === '' ? '' : null);
        }
        if ($value === null) {
            return null;
        }
        if (is_array($value) && isset($m->items)) {
            return array_map(function (mixed $element) use ($m): \stdClass {
                $built = new \stdClass();
                foreach ((array) $m->items as $key => $inner) {
                    $v = $this->valueOf($inner, $element);
                    if ($v !== null) {
                        Value::set($built, (string) $key, $v);
                    }
                }

                return $built;
            }, $value);
        }
        // Objects and lists travel as they are: translations and transforms are for single values.
        if (is_array($value) || $value instanceof \stdClass) {
            return $value;
        }
        if (isset($m->map) && property_exists($m->map, Js::text($value))) {
            $value = $m->map->{Js::text($value)};
        }

        return self::transform($value, $m->transform ?? []);
    }

    /** @param list<string> $names */
    private static function transform(mixed $value, array $names): mixed
    {
        foreach ($names as $name) {
            [$key, $argument] = explode(':', $name, 2) + [1 => null];
            $s = Js::text($value);
            $plain = $argument === null;
            $with = $argument !== null && $argument !== '' && Js::length($argument) <= 40;
            $value = match (true) {
                $plain && $key === 'digits_only' => preg_replace('/[^0-9]/', '', $s),
                $plain && $key === 'prefix_plus' => '+' . preg_replace('/^\+/', '', $s),
                $plain && $key === 'to_string' => $s,
                $plain && $key === 'to_number' => Js::toNumber($value),
                $plain && $key === 'trim' => Js::trim($s),
                $plain && $key === 'upper' => mb_strtoupper($s, 'UTF-8'),
                $plain && $key === 'lower' => mb_strtolower($s, 'UTF-8'),
                $with && $key === 'prefix' => $argument . $s,
                $with && $key === 'suffix' => $s . $argument,
                $with && $key === 'country' && preg_match('/^[0-9]{1,4}$/D', $argument) === 1 => self::country($s, $argument),
                default => throw new \RuntimeException("unknown transform: {$name}"),
            };
        }

        return $value;
    }

    /** A national phone number gets its country code; one that already starts with it is kept. */
    private static function country(string $value, string $code): string
    {
        $digits = preg_replace('/^00/', '', preg_replace('/[^0-9]/', '', $value));

        return str_starts_with($digits, $code) && strlen($digits) > 8 ? $digits : $code . preg_replace('/^0/', '', $digits);
    }

    /** Whether a mapping reads anything marked sensitive, directly, inside it, or through a template. */
    private function readsSensitive(\stdClass $m): bool
    {
        preg_match_all('/\{([^{}]*)\}/', $m->template ?? '', $found);
        $within = static function (mixed $field) use (&$within): bool {
            if (!$field instanceof \stdClass) {
                return false;
            }
            if (!empty($field->sensitive) || (isset($field->items) && $within($field->items))) {
                return true;
            }
            foreach ((array) ($field->properties ?? []) as $child) {
                if ($within($child)) {
                    return true;
                }
            }

            return false;
        };
        foreach ([$m->from ?? '', ...$found[1]] as $ref) {
            if (!str_starts_with($ref, 'input.')) {
                continue;
            }
            $field = (object) ['type' => 'object', 'properties' => $this->inputSchema->properties ?? new \stdClass()];
            foreach (explode('.', substr($ref, 6)) as $part) {
                $field = isset($field->properties) ? Value::get($field->properties, $part) : null;
                if (!empty($field->sensitive)) {
                    return true;
                }
                if ($field === null) {
                    break;
                }
            }
            if ($within($field)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{method:string,url:string,headers:array<string,string>,body:?string,derived:list<string>} */
    private function buildRequest(\stdClass $request, ?string $idempotencyHeader): array
    {
        $spec = $this->spec;
        $base = $spec->base_url->live ?? null;
        if (Url::problem($base) !== null) {
            throw new \RuntimeException('address not allowed');
        }
        foreach ($spec->credential_fields as $field) {
            if (($this->credentials[$field->name] ?? '') === '') {
                throw new \RuntimeException("missing credential: {$field->name}");
            }
        }

        $roots = ['input' => $this->input, 'credentials' => (object) $this->credentials, 'step' => $this->steps];
        $path = preg_replace_callback('/\{(input|credentials|step)\.([a-z0-9_.]+)\}/', static function (array $m) use ($roots): string {
            $v = Js::scalar(Value::path($roots[$m[1]], $m[2]));
            if ($v === null || $v === '' || $v === '.' || $v === '..') {
                throw new \RuntimeException("missing path value: {$m[2]}");
            }

            return Js::uriComponent($v);
        }, $request->path);
        $url = Url::join($base, $path);
        if ($url->host !== strtolower((string) parse_url($base, PHP_URL_HOST))) {
            throw new \RuntimeException('address not allowed');
        }

        // A transformed or composed value must be hidden as well as the original.
        $derived = [];
        $produce = function (\stdClass $m) use (&$derived): mixed {
            $v = $this->valueOf($m);
            if ($this->readsSensitive($m)) {
                array_push($derived, ...Value::leaves($v));
            }

            return $v;
        };

        $headers = [];
        foreach ((array) ($request->headers ?? []) as $name => $m) {
            $v = Js::scalar($produce($m));
            if ($v !== null) {
                $headers[(string) $name] = $v;
            }
        }
        foreach ((array) ($request->query ?? []) as $name => $m) {
            $v = Js::scalar($produce($m));
            if ($v !== null) {
                $url->setParam((string) $name, $v);
            }
        }

        $fields = new \stdClass();
        $flat = [];
        $mappings = (array) ($request->body ?? []);
        // Providers reading XML often care about the order of elements.
        $keys = array_unique([...($request->order ?? []), ...array_map('strval', array_keys($mappings))]);
        foreach ($keys as $key) {
            if (!array_key_exists($key, $mappings)) {
                continue;
            }
            $v = $produce($mappings[$key]);
            if ($v === null) {
                continue;
            }
            if ($request->format === 'form') {
                $flat[] = [$key, Js::text($v)];
            } else {
                Value::set($fields, $key, $v);
            }
        }
        $body = null;
        if ($request->method !== 'GET' && $request->method !== 'DELETE') {
            [$body, $type] = match ($request->format) {
                'json' => [Js::json($fields), 'application/json'],
                'xml' => [Xml::write($fields), 'application/xml; charset=utf-8'],
                default => [Js::form($flat), 'application/x-www-form-urlencoded'],
            };
            $headers['Content-Type'] = $type;
        }
        if ($idempotencyHeader) {
            $headers[$idempotencyHeader] = $this->operationId;
        }

        $auth = $spec->auth;
        $cred = fn (string $name) => $this->credentials[$name] ?? '';
        if ($auth->type === 'bearer') {
            $headers['Authorization'] = 'Bearer ' . $cred($auth->credential);
        } elseif ($auth->type === 'api_key') {
            if ($auth->in === 'header') {
                $headers[$auth->name] = $cred($auth->credential);
            } else {
                $url->setParam($auth->name, $cred($auth->credential));
            }
        } elseif ($auth->type === 'basic') {
            $value = base64_encode($cred($auth->username) . ':' . $cred($auth->password));
            $derived[] = $value;
            $headers['Authorization'] = "Basic {$value}";
        } elseif ($auth->type === 'hmac') {
            $timestamp = (string) $this->now;
            $parts = [
                'method' => $spec->request->method, 'path' => $url->pathname(), 'query' => $url->query(),
                'body' => $body ?? '', 'timestamp' => $timestamp,
            ];
            $payload = preg_replace_callback('/\{(method|path|query|body|timestamp)\}/', static fn (array $m) => $parts[$m[1]], $auth->payload);
            $mac = hash_hmac(strtolower(str_replace('-', '', $auth->algorithm)), $payload, $cred($auth->secret), true);
            $signature = $auth->encoding === 'base64' ? base64_encode($mac) : bin2hex($mac);
            $derived[] = $signature;
            $headers[$auth->header] = ($auth->prefix ?? '') . $signature;
            if (!empty($auth->timestamp_header)) {
                $headers[$auth->timestamp_header] = $timestamp;
            }
        } elseif ($auth->type === 'oauth2' || $auth->type === 'jwt_bearer') {
            $token = $auth->type === 'oauth2' ? $this->oauthToken() : $this->jwtToken();
            $derived[] = $token;
            $headers['Authorization'] = "Bearer {$token}";
        }

        return ['method' => $request->method, 'url' => (string) $url, 'headers' => $headers, 'body' => $body, 'derived' => $derived];
    }

    private function oauthToken(): string
    {
        $auth = $this->spec->auth;
        $url = $auth->token_url->live ?? null;
        if (Url::problem($url) !== null) {
            throw new \RuntimeException('token address not allowed');
        }
        $form = [['grant_type', 'client_credentials']];
        if (!empty($auth->scope)) {
            $form[] = ['scope', $auth->scope];
        }
        $basic = base64_encode(($this->credentials[$auth->client_id] ?? '') . ':' . ($this->credentials[$auth->client_secret] ?? ''));

        return $this->token($url, ['Content-Type' => 'application/x-www-form-urlencoded', 'Authorization' => "Basic {$basic}"], Js::form($form));
    }

    private function jwtToken(): string
    {
        $auth = $this->spec->auth;
        $url = $auth->token_url->live ?? null;
        if (Url::problem($url) !== null) {
            throw new \RuntimeException('token address not allowed');
        }
        // The key as pasted from a service account file: headers, spaces and written "\n" are ignored.
        $pem = preg_replace('/\\\\n|-----[A-Z ]+-----|\s+/', '', $this->credentials[$auth->private_key] ?? '');
        $key = openssl_pkey_get_private("-----BEGIN PRIVATE KEY-----\n" . chunk_split($pem, 64, "\n") . "-----END PRIVATE KEY-----\n");
        if ($key === false) {
            throw new \RuntimeException('the private key cannot be read');
        }
        $claims = [];
        if (isset($this->credentials[$auth->issuer])) {
            $claims['iss'] = $this->credentials[$auth->issuer];
        }
        $claims['aud'] = !empty($auth->audience) ? $auth->audience : $url;
        if (!empty($auth->scope)) {
            $claims['scope'] = $auth->scope;
        }
        $claims['iat'] = $this->now;
        $claims['exp'] = $this->now + 600;
        $part = static fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $head = $part(Js::json((object) ['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $part(Js::json((object) $claims));
        if (!openssl_sign($head, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('the private key cannot be read');
        }

        return $this->token($url, ['Content-Type' => 'application/x-www-form-urlencoded'], Js::form([
            ['grant_type', 'urn:ietf:params:oauth:grant-type:jwt-bearer'],
            ['assertion', "{$head}." . $part($signature)],
        ]));
    }

    private function token(string $url, array $headers, string $body): string
    {
        $res = ($this->fetcher)('POST', $url, $headers, $body, $this->spec->timeout_ms);
        if ($res['status'] !== 200) {
            throw new \RuntimeException("token refused: HTTP {$res['status']}");
        }
        $token = Value::get(Value::parseJson(substr($res['body'], 0, 65536)), 'access_token');
        if (!is_string($token) || $token === '') {
            throw new \RuntimeException('no token in the answer');
        }

        return $token;
    }

    /**
     * @param list<string> $derived
     * @param array<string,string> $credentials
     */
    private function mask(string $text, array $derived, array $credentials): string
    {
        $hidden = [
            ...array_values($credentials),
            ...$derived,
            ...Schema::sensitiveValues($this->inputSchema->properties ?? new \stdClass(), $this->input),
        ];
        $forms = [];
        foreach ($hidden as $v) {
            $v = (string) $v;
            if ($v !== '' && Js::length($v) >= 3) {
                $forms[] = $v;
                $forms[] = Js::uriComponent($v);
            }
        }
        $forms = array_values(array_unique($forms));
        // Longest first so a part never hides a whole.
        usort($forms, static fn (string $a, string $b) => Js::length($b) <=> Js::length($a));
        foreach ($forms as $v) {
            $text = str_replace($v, self::MASK, $text);
        }

        return $text;
    }

    private function maskDeep(mixed $value, callable $mask): mixed
    {
        if (is_string($value)) {
            return $mask($value);
        }
        if (is_array($value)) {
            return array_map(fn ($v) => $this->maskDeep($v, $mask), $value);
        }
        if ($value instanceof \stdClass) {
            $out = new \stdClass();
            foreach ((array) $value as $k => $v) {
                $out->{$k} = $this->maskDeep($v, $mask);
            }

            return $out;
        }

        return $value;
    }

    /** Reads the mapped fields of an answer, or of one object or list element inside it. */
    private function readOutput(mixed $source, \stdClass $mapping, \stdClass $schema, callable $mask): \stdClass
    {
        $out = new \stdClass();
        foreach ((array) $mapping as $name => $o) {
            $name = (string) $name;
            $field = Value::get($schema, $name);
            if (!$field instanceof \stdClass) {
                continue;
            }
            $v = Value::path($source, $o->path);
            if ($v === null) {
                continue;
            }
            if ($field->type === 'array') {
                // XML repeats elements: one reads as a single value, none as empty text.
                $list = array_slice(is_array($v) ? $v : ($v === '' ? [] : [$v]), 0, 500);
                $out->{$name} = isset($o->fields)
                    ? array_map(fn ($element) => $this->readOutput($element, $o->fields, $field->items->properties ?? new \stdClass(), $mask), $list)
                    : $this->maskDeep($list, $mask);
            } elseif ($field->type === 'object') {
                $out->{$name} = isset($o->fields)
                    ? $this->readOutput($v, $o->fields, $field->properties ?? new \stdClass(), $mask)
                    : $this->maskDeep($v, $mask);
            } else {
                $single = Js::scalar($v);
                if ($single === null) {
                    continue;
                }
                $out->{$name} = isset($o->map) && property_exists($o->map, $single) ? $o->map->{$single} : $mask($single);
            }
        }

        return $out;
    }
}
