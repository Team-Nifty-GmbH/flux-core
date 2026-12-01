<?php

use Illuminate\Support\Facades\Log;
use Monolog\Handler\NullHandler;
use function Livewire\invade;

test('the deprecations log channel is defined at boot so an octane config clone carries it', function (): void {
    config(['logging.channels.deprecations' => null]);

    $provider = new FluxErp\FluxServiceProvider($this->app);
    invade($provider)->registerConfig();
    $provider->callBootedCallbacks();
    $this->app->instance('config', clone $this->app['config']);
    Log::forgetChannel('deprecations');

    expect(config('logging.channels.deprecations'))
        ->not->toBeNull()
        ->toBe(config('logging.channels.null'))
        ->and(Log::channel('deprecations')->getLogger()->getHandlers())
        ->sequence(fn ($handler) => $handler->toBeInstanceOf(NullHandler::class));
});

test('the deprecations log channel follows the configured deprecations channel', function (): void {
    config([
        'logging.channels.deprecations' => null,
        'logging.deprecations.channel' => 'stderr',
    ]);

    $provider = new FluxErp\FluxServiceProvider($this->app);
    invade($provider)->registerConfig();
    $provider->callBootedCallbacks();

    expect(config('logging.channels.deprecations'))->not->toBeNull()
        ->toBe(config('logging.channels.stderr'));
});

test('an app defined deprecations log channel is kept', function (): void {
    config(['logging.channels.deprecations' => ['driver' => 'single', 'path' => 'deprecations.log']]);

    $provider = new FluxErp\FluxServiceProvider($this->app);
    invade($provider)->registerConfig();
    $provider->callBootedCallbacks();

    expect(config('logging.channels.deprecations'))->toBe(['driver' => 'single', 'path' => 'deprecations.log']);
});
