<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;

test('toCalendarEvent returns the birthday title as plain text with an icon', function (): void {
    $address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'company' => null,
        'firstname' => 'Jörg',
        'lastname' => 'Groß & Klein',
        'date_of_birth' => '1980-07-10',
    ]);

    $event = $address->toCalendarEvent(['start' => '2026-07-01', 'end' => '2026-07-31']);

    expect(data_get($event, 'title'))->toBe($address->name . ' (46)')
        ->and(data_get($event, 'extendedProps.titleIcon'))->toBe('gift');
});
