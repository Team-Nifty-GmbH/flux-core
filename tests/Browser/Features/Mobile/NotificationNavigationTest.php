<?php

/**
 * Loads the bridge into the page with stubbed Capacitor plugins, taps a notification
 * and returns where the page wants to go. {origin} and {host} stand for the open server.
 */
function tapNotification(
    array $data,
    array $servers = [],
    bool $livewire = true,
    ?string $history = null,
    ?string $connected = null,
    bool $preferences = true
): array {
    $bridge = json_encode(file_get_contents(dirname(__DIR__, 4) . '/resources/js/nuxbe-bridge.js'));
    $data = json_encode($data, JSON_FORCE_OBJECT);
    $livewire = json_encode($livewire);
    $connected = json_encode($connected);
    $preferences = json_encode($preferences);
    $history = json_encode($history ?? json_encode(array_map(fn (string $url): array => ['url' => $url], $servers)));

    return visit('/login')->script(<<<JS
        async () => {
            const fill = (value) => value
                .replaceAll('{origin}', location.origin)
                .replaceAll('{host}', location.hostname);
            const data = Object.fromEntries(
                Object.entries({$data}).map(([key, value]) => [key, fill(value)]),
            );
            const opened = [];
            let tap;

            window.navigation.addEventListener('navigate', (event) => {
                opened.push(event.destination.url.replace(location.origin, '{origin}'));
                event.preventDefault();
            });
            window.Livewire = {$livewire}
                ? { navigate: (path) => opened.push('livewire:' + path) }
                : undefined;
            window.Capacitor = {
                Plugins: {
                    Preferences: {
                        get: ({ key }) => {$preferences}
                            ? Promise.resolve({
                                value: key === 'server_history' ? fill({$history}) : {$connected},
                            })
                            : new Promise(() => {}),
                    },
                    PushNotifications: {
                        addListener: (name, listener) => { tap = listener; },
                    },
                },
            };

            const url = URL.createObjectURL(new Blob([{$bridge}], { type: 'text/javascript' }));
            await import(url);

            let error = null;
            try {
                await Promise.race([
                    tap({ notification: { data } }),
                    new Promise((resolve) => setTimeout(resolve, 1000)),
                ]);
            } catch (e) {
                error = e.message;
            }
            await new Promise((resolve) => setTimeout(resolve, 200));

            return { opened, error };
        }
    JS);
}

test('a notification of the open server navigates within the page', function (string $url): void {
    expect(tapNotification(['url' => $url, 'path' => '/orders/1?tab=a']))
        ->toBe(['opened' => ['livewire:/orders/1?tab=a'], 'error' => null]);
})->with([
    'same address' => '{origin}',
    'sent without the port' => 'http://{host}',
]);

test('a notification of the open server loads the page without livewire', function (): void {
    expect(tapNotification(['url' => '{origin}', 'path' => '/orders/1?tab=a'], livewire: false))
        ->toBe(['opened' => ['{origin}/login-mobile?redirect=%2Forders%2F1%3Ftab%3Da'], 'error' => null]);
});

test('a notification of another server of the app opens it', function (string $url, string $server): void {
    expect(tapNotification(
        ['url' => $url, 'path' => '/orders/1'],
        ['https://first.example', 'https://second.example:8443']
    ))
        ->toBe(['opened' => [$server . '/login-mobile?redirect=%2Forders%2F1'], 'error' => null]);
})->with([
    'default port' => ['https://first.example', 'https://first.example'],
    'own port' => ['https://second.example:8443', 'https://second.example:8443'],
    'sent without the port' => ['https://second.example', 'https://second.example:8443'],
]);

test('a notification of the server the app is connected to opens it', function (string $history): void {
    expect(tapNotification(
        ['url' => 'https://first.example', 'path' => '/orders/1'],
        history: $history,
        connected: 'https://first.example'
    ))
        ->toBe(['opened' => ['https://first.example/login-mobile?redirect=%2Forders%2F1'], 'error' => null]);
})->with([
    'empty server list' => '[]',
    'unreadable server list' => '{',
]);

test('a notification of the open server does not wait for the preferences', function (): void {
    expect(tapNotification(['url' => '{origin}', 'path' => '/orders/1'], preferences: false))
        ->toBe(['opened' => ['livewire:/orders/1'], 'error' => null]);
});

test('a notification without a usable target is ignored', function (array $data, ?string $history = null): void {
    expect(tapNotification($data, ['https://first.example'], history: $history))
        ->toBe(['opened' => [], 'error' => null]);
})->with([
    'server not in the app' => [['url' => 'https://other.example', 'path' => '/orders/1']],
    'other port' => [['url' => 'https://first.example:8443', 'path' => '/orders/1']],
    'not a web address' => [['url' => 'ftp://first.example', 'path' => '/orders/1']],
    'invalid address' => [['url' => 'https://', 'path' => '/orders/1']],
    'no path' => [['url' => '{origin}', 'path' => 'orders/1']],
    'full address as path' => [['url' => '{origin}', 'path' => 'https://other.example/orders/1']],
    'two slashes' => [['url' => '{origin}', 'path' => '//orders/1']],
    'empty path segments' => [['url' => '{origin}', 'path' => '/.//orders/1']],
    'empty path segments after a step back' => [['url' => '{origin}', 'path' => '/a/..//orders/1']],
    'mobile login' => [['url' => '{origin}', 'path' => '/login-mobile?platform=ios']],
    'unreadable server list' => [['url' => 'https://first.example', 'path' => '/orders/1'], '{'],
]);
