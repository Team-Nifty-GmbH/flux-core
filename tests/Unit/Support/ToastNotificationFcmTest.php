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
