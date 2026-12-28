<?php

use function Livewire\invade;

test('octane workers from the flux config reach the frankenphp caddyfile', function (): void {
    config(['flux.octane.workers' => '4', 'octane.caddy.env' => []]);

    invade(new FluxErp\FluxServiceProvider($this->app))->registerConfig();

    expect(config('octane.caddy.env.CADDY_SERVER_WORKER_DIRECTIVE'))->toBe('num 4');
});

test('without octane workers the frankenphp default stays', function (): void {
    config(['flux.octane.workers' => null, 'octane.caddy.env' => []]);

    invade(new FluxErp\FluxServiceProvider($this->app))->registerConfig();

    expect(config('octane.caddy.env'))->toBe([]);
});
