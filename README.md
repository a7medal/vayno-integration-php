# vayno/integration (PHP)

Server library for VAYNO Integration. PHP 8.1 or later with `curl`, `json` and
`mbstring` (`openssl` for service account sign-in). No other dependencies.

> **Preview.** The VAYNO Integration service is not open yet. Nothing here is stable before
> version 1.0.

```
composer require vayno/integration
```

## Use

```php
use Vayno\Integration\Client;

$vayno = new Client(); // reads VAYNO_KEY (and VAYNO_URL)

$operation = $vayno->createOperation(
    'payment.create',
    ['amount' => 12750, 'currency' => 'MRU', 'customer_phone' => '22246918370'],
    idempotencyKey: "order-{$order->id}",
    reference: (string) $order->id,
);

if ($operation->succeeded()) {
    // Accepted by the provider, not yet settled.
} elseif ($operation->failed()) {
    // Refused: $operation->error
} else {
    // 'unknown' or 'processing': check later, never send again.
}
```

Also: `retrieveOperation`, `listOperations`, `waitForOperation`, `listConnections`,
`disableConnection`, `sendEvent`, `verifyWebhook`, `rotateWebhookSecret`, `health`.

## What it does for you

- Requires an idempotency key for every operation.
- Retries network errors and 5xx answers with the same key (twice by default).
- Never retries an operation because of its status: `unknown` is returned to you.
- Never follows redirects, and refuses plain `http` except on localhost.
- `VaynoException::$errorCode` is stable. `ConnectionException` means you do not know whether the
  request was accepted: call again later with the same key.

PHP cannot tell an empty list from an empty object. An empty `input` or event `data` is sent as
`{}`; an empty array nested inside them is sent as `[]`.

## Webhooks

```php
use Vayno\Integration\SignatureException;
use Vayno\Integration\Webhook;

try {
    $event = Webhook::verify(
        file_get_contents('php://input'),               // the raw body
        $_SERVER['HTTP_VAYNO_SIGNATURE'] ?? null,
        getenv('VAYNO_WEBHOOK_SECRET'),
    );
} catch (SignatureException) {
    http_response_code(400);
    exit;
}
handleOnce($event['id'], $event); // notifications can arrive twice
http_response_code(204);
```

## Laravel

The service provider is discovered automatically. Set `VAYNO_KEY` and `VAYNO_WEBHOOK_SECRET`,
then ask for `Vayno\Integration\Client` in your classes.

Laravel 11 and later has no `routes/api.php` until you run `php artisan install:api`.

```php
// routes/api.php
use Vayno\Integration\Laravel\VerifyVaynoSignature;

Route::post('/vayno', function (Request $request) {
    $event = $request->attributes->get('vayno_event');
    // handle it once, by $event['id']
    return response()->noContent();
})->middleware(VerifyVaynoSignature::class);
```

## Private execution

A connection can be published to run on **your** server. Your provider secrets stay here: VAYNO
sends the definition, this library calls the provider, and only the mapped result goes back.

```php
use Vayno\Integration\Client;
use Vayno\Integration\PrivateExecution;

$vayno = new Client(private: new PrivateExecution(
    secrets: ['payment.create' => ['token' => getenv('PROVIDER_TOKEN')]],
    allowHosts: ['api.provider.com'], // exact names, nothing else is contacted
));
```

`createOperation` is used as usual. The provider is called at most once. Only public https
addresses on port 443 are reached, redirects are not followed, and an answer over 1 MB is dropped.

- Without secrets for the capability, or with a host outside `allowHosts`, nothing is sent and an
  exception tells why. The operation was already created, so VAYNO closes it as `unknown` after
  about 10 minutes.
- If PHP is stopped during the call (time limit, worker restart), the operation also becomes
  `unknown`. Set `max_execution_time` above the provider's timeout.
- A provider that must be asked again later (a `pending` step) cannot be followed from your
  server: the operation is recorded `unknown`.

In Laravel, set `VAYNO_ALLOW_HOSTS` and publish the configuration
(`php artisan vendor:publish --tag=vayno-config`) to add your secrets.

## Command line

Composer installs the command in `vendor/bin`.

```
vendor/bin/vayno login           # asks for the key without showing it
vendor/bin/vayno doctor
vendor/bin/vayno ping
vendor/bin/vayno send payment.create --file payment.json --key order-1042
vendor/bin/vayno listen          # receive signed notifications locally
vendor/bin/vayno --help
```

It has the same commands, options and exit codes as the Node command (0 done, 1 error, 2 failed,
3 unknown or processing) and shares its `~/.vayno/config.json`. A key is never accepted as an
argument, a live key acts only with `--live`, and messages are in English or French
(`--lang`). The command holds no provider secrets: use it with connections that run at VAYNO.

## Tests

```
php tests/run.php
```

## License

MIT
