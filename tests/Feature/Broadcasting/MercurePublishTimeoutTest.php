<?php

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Broadcast;

beforeEach(function (): void {
    $this->silentHub = stream_socket_server('tcp://127.0.0.1:0');

    config([
        'broadcasting.connections.mercure' => [
            'driver' => 'mercure',
            'url' => 'http://' . stream_socket_get_name($this->silentHub, false) . '/.well-known/mercure',
            'public_url' => 'http://localhost/.well-known/mercure',
            'secret' => str_repeat('s', 32),
            'cookie_name' => 'mercureAuthorization',
        ],
    ]);
    Broadcast::purge('mercure');
});

afterEach(function (): void {
    fclose($this->silentHub);
});

test('a hub that never answers fails the broadcast after two seconds', function (): void {
    $start = microtime(true);

    expect(fn () => Broadcast::connection('mercure')->broadcast(['orders'], 'OrderUpdated'))
        ->toThrow(BroadcastException::class);

    expect(microtime(true) - $start)->toBeGreaterThan(1.5)->toBeLessThan(5);
});

test('the time a broadcast may take is configurable', function (): void {
    config(['flux.broadcasting.mercure_timeout' => 0.5]);

    $start = microtime(true);

    expect(fn () => Broadcast::connection('mercure')->broadcast(['orders'], 'OrderUpdated'))
        ->toThrow(BroadcastException::class);

    expect(microtime(true) - $start)->toBeLessThan(1.5);
});

test('client options of the connection win over the defaults', function (): void {
    config(['broadcasting.connections.mercure.client_options' => ['timeout' => 0.5, 'max_duration' => 0.5]]);

    $start = microtime(true);

    expect(fn () => Broadcast::connection('mercure')->broadcast(['orders'], 'OrderUpdated'))
        ->toThrow(BroadcastException::class);

    expect(microtime(true) - $start)->toBeLessThan(1.5);
});
