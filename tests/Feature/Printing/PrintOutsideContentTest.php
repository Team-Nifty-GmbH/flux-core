<?php

use FluxErp\Actions\Printing;
use FluxErp\Models\Communication;

test('the communication print treats inline scripts of the mail as text', function (): void {
    $marker = storage_path('framework/testing-communication-print-' . uniqid());

    $communication = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'to' => [],
        'html_body' => '<p>Hello</p><script type="text/php">file_put_contents(\'' . $marker . '\', \'1\');</script>',
    ]);

    Printing::make([
        'model_type' => $communication->getMorphClass(),
        'model_id' => $communication->getKey(),
        'view' => 'communication',
        'preview' => true,
    ])
        ->validate()
        ->execute();

    expect(file_exists($marker))->toBeFalse();

    @unlink($marker);
});

test('the address label prints the address lines as text', function (): void {
    $address = FluxErp\Models\Address::factory()->create([
        'contact_id' => FluxErp\Models\Contact::factory()->create()->getKey(),
        'company' => 'Shop <b>GmbH</b>',
    ]);

    $html = Printing::make([
        'model_type' => $address->getMorphClass(),
        'model_id' => $address->getKey(),
        'view' => 'address-label',
        'html' => true,
    ])
        ->validate()
        ->execute()
        ->toHtml();

    expect($html)->not->toContain('Shop <b>GmbH</b>');
});
