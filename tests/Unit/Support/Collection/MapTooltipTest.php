<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Order;
use FluxErp\Support\Collection\OrderCollection;

test('the address map tooltip escapes the address', function (): void {
    $address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'company' => '<img src=x onerror=alert(1)>',
        'street' => 'Main Street 1',
    ]);

    $tooltip = data_get(
        Address::query()
            ->whereKey($address->getKey())
            ->get()
            ->toMap()
            ->first(),
        'tooltip'
    );

    expect($tooltip)
        ->toContain('&lt;img src=x onerror=alert(1)&gt;')
        ->toContain('Main Street 1')
        ->not->toContain('<img');
});

test('the order map tooltip escapes the delivery address', function (): void {
    $order = new Order();
    $order->id = 1;
    $order->address_delivery = [
        'street' => '<img src=x onerror=alert(1)>',
        'zip' => '87435',
        'city' => 'Kempten',
        'latitude' => 47.72,
        'longitude' => 10.31,
    ];

    $tooltip = data_get(
        (new OrderCollection([$order]))
            ->toMap()
            ->first(),
        'tooltip'
    );

    expect($tooltip)
        ->toContain('&lt;img src=x onerror=alert(1)&gt;')
        ->toContain('87435 Kempten')
        ->not->toContain('<img');
});
