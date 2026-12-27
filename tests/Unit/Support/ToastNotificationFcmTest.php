<?php

use FluxErp\Support\Notification\ToastNotification\ToastNotification;

test('a toast notification sends plain text without html entities to fcm', function (): void {
    $payload = ToastNotification::make()
        ->title('<b>Order</b> &quot;A &amp; B&quot;')
        ->description('<p>It&#039;s ready for &quot;Sample &amp; Co&quot;</p>')
        ->toFcm()
        ->jsonSerialize();

    expect(data_get($payload, 'title'))->toBe('Order "A & B"')
        ->and(data_get($payload, 'body'))->toBe('It\'s ready for "Sample & Co"');
});

test('a toast notification sends the server and the path of its link to fcm', function (string $link, string $server, string $path): void {
    expect(ToastNotification::make()->title('Order')->href($link)->toFcmData())
        ->toBe(['url' => $server, 'path' => $path]);
})->with([
    'default port' => ['https://flux.example/orders/1?tab=a', 'https://flux.example', '/orders/1?tab=a'],
    'start page' => ['https://flux.example', 'https://flux.example', '/'],
    'start page with a query' => ['https://flux.example?tab=a', 'https://flux.example', '/?tab=a'],
    'own port' => ['https://flux.example:8443/orders/1', 'https://flux.example:8443', '/orders/1'],
]);
