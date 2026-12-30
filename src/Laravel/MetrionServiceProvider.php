<?php

declare(strict_types=1);

namespace Metrion\Laravel;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Metrion\Metrion;
use Psr\Http\Client\ClientInterface;

class MetrionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/metrion.php', 'metrion');

        $this->app->singleton(Metrion::class, static function ($app): Metrion {
            $config = $app['config']['metrion'];
            return new Metrion(
                secretKey: (string) ($config['secret_key'] ?? ''),
                baseUrl: (string) ($config['base_url'] ?? Metrion::DEFAULT_BASE_URL),
                relayTarget: ($config['relay']['target'] ?? null) ?: null,
                relayPath: ($config['relay']['path'] ?? null) ?: null,
                cookieNames: (array) ($config['cookie_names'] ?? []),
                timeout: (float) ($config['timeout'] ?? 10.0),
                identityTimeout: (float) ($config['identity_timeout'] ?? 2.0),
                // A PSR-18 client the application bound is used: it has the application's proxy and TLS settings.
                httpClient: $app->bound(ClientInterface::class) ? $app->make(ClientInterface::class) : null,
                // The application's cache keeps the installation config between requests.
                cache: $app['cache.store'],
                logger: $app['log'],
            );
        });
        $this->app->alias(Metrion::class, 'metrion');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../../config/metrion.php' => $this->app->configPath('metrion.php')], 'metrion-config');

        // Registered on its own, in no middleware group: the `web` group would start a session,
        // check a CSRF token the script does not have, and encrypt the cookies Metrion sets.
        $path = trim((string) $this->app['config']->get('metrion.relay.path'), '/');
        if ($path !== '' && !$this->app->routesAreCached()) {
            Route::match(['GET', 'POST'], $path . '/{any}', RelayController::class)
                ->where('any', '.*')
                ->name('metrion.relay');
        }
    }
}
