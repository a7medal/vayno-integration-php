<?php

declare(strict_types=1);

namespace Vayno\Integration\Laravel;

use Illuminate\Support\ServiceProvider;
use Vayno\Integration\Client;
use Vayno\Integration\PrivateExecution;

/** Registered by Laravel's package discovery. */
final class VaynoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/vayno.php', 'vayno');
        $this->app->singleton(Client::class, fn ($app) => new Client(
            apiKey: $app['config']->get('vayno.key'),
            baseUrl: $app['config']->get('vayno.url'),
            webhookSecret: $app['config']->get('vayno.webhook_secret'),
            private: $app['config']->get('vayno.private.allow_hosts')
                ? new PrivateExecution($app['config']->get('vayno.private.secrets', []), $app['config']->get('vayno.private.allow_hosts'))
                : null,
        ));
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../../config/vayno.php' => $this->app->configPath('vayno.php')], 'vayno-config');
    }
}
