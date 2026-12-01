<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;

test('the address map clusters markers at the same spot', function (): void {
    $contact = Contact::factory()->create();
    Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
        'latitude' => 49.4521,
        'longitude' => 11.0767,
    ]);

    $page = visit('/contacts/contacts/' . $contact->getKey())
        ->assertNoSmoke();

    waitForCondition($page, <<<'JS'
        () => !! document.querySelector('#map .leaflet-marker-icon')
    JS, 15000);

    $page->script(<<<'JS'
        async () => {
            const map = Alpine.$data(document.querySelector('#map').closest('[x-data]'));

            await map.addMarkers([
                { latitude: 49.4521, longitude: 11.0767 },
                { latitude: 49.4521, longitude: 11.0767, count: 2 },
            ]);
        }
    JS);

    waitForCondition($page, <<<'JS'
        () => !! document.querySelector('#map .marker-cluster')
    JS, 15000);

    $cluster = $page->script(<<<'JS'
        () => {
            const cluster = document.querySelector('#map .marker-cluster');

            return {
                className: cluster.className,
                count: cluster.textContent.trim(),
            };
        }
    JS);

    expect($cluster['count'])->toBe('3')
        ->and($cluster['className'])->toContain('marker-cluster-small');
});
