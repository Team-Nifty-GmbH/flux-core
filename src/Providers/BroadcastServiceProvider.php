<?php

namespace FluxErp\Providers;

use FluxErp\Support\Broadcasting\CombinedBroadcaster;
use FluxErp\Support\Broadcasting\FluxBroadcastManager;
use FluxErp\Support\Broadcasting\FluxMercureBroadcaster;
use FluxErp\Support\Broadcasting\MercureHubConfig;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        resolve_static(MercureHubConfig::class, 'apply');

        Broadcast::routes();

        require __DIR__ . '/../../routes/channels.php';
    }

    public function register(): void
    {
        $this->app->extend(
            BroadcastManager::class,
            fn (BroadcastManager $manager, Application $app): FluxBroadcastManager => app(
                FluxBroadcastManager::class,
                ['app' => $app]
            )
        );

        $this->callAfterResolving(
            BroadcastManager::class,
            fn (BroadcastManager $manager) => $manager->extend(
                'mercure',
                function (Application $app, array $config) use ($manager): FluxMercureBroadcaster {
                    // Without a config cache another provider can resolve the driver before boot()
                    // applied the hub config, so the publish token would miss the hub audience.
                    resolve_static(MercureHubConfig::class, 'apply');
                    $config['claims']['aud'] ??= config('broadcasting.connections.mercure.claims.aud');
                    $config['client_events'] ??= false;
                    $timeout = (float) config('flux.broadcasting.mercure_timeout', 2);

                    if ($timeout > 0) {
                        $config['client_options'] = array_merge(
                            ['timeout' => $timeout, 'max_duration' => $timeout],
                            data_get($config, 'client_options') ?? []
                        );
                    }

                    return resolve_static(
                        FluxMercureBroadcaster::class,
                        'fromBroadcaster',
                        [(fn () => $this->createMercureDriver($config))->call($manager)]
                    );
                }
            )
        );

        $this->callAfterResolving(
            BroadcastManager::class,
            fn (BroadcastManager $manager) => $manager->extend(
                'combined',
                fn (Application $app, array $config): CombinedBroadcaster => app(
                    CombinedBroadcaster::class,
                    [
                        'broadcasters' => array_map(
                            fn (string $connection): Broadcaster => $app->make(BroadcastManager::class)
                                ->connection($connection),
                            $config['connections']
                        ),
                    ]
                )
            )
        );
    }
}
