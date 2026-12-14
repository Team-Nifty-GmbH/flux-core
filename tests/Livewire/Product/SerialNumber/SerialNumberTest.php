<?php

use FluxErp\Livewire\Product\SerialNumber\SerialNumber as SerialNumberView;
use FluxErp\Models\Product;
use FluxErp\Models\SerialNumber;
use FluxErp\Models\StockPosting;
use FluxErp\Models\Warehouse;
use Livewire\Livewire;

test('renders successfully', function (): void {
    $warehouse = Warehouse::factory()->create();
    $product = Product::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create();

    $serialNumber = SerialNumber::factory()->create();

    StockPosting::factory()->create([
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'serial_number_id' => $serialNumber->id,
        'posting' => 1,
    ]);

    Livewire::test(SerialNumberView::class, ['id' => $serialNumber->id])
        ->assertOk();
});

test('saving keeps the form and stores the changed serial number', function (): void {
    $serialNumber = SerialNumber::factory()->create(['serial_number' => 'SN-OLD']);

    Livewire::test(SerialNumberView::class, ['id' => $serialNumber->id])
        ->call('startEdit')
        ->set('serialNumber.serial_number', 'SN-NEW')
        ->call('save')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('edit', false)
        ->assertSet('serialNumber.id', $serialNumber->id)
        ->assertSet('serialNumber.serial_number', 'SN-NEW');

    expect($serialNumber->refresh()->serial_number)->toBe('SN-NEW');
});

test('the general tab binds read only to the edit state of the page', function (): void {
    $serialNumber = SerialNumber::factory()->create();

    Livewire::test(SerialNumberView::class, ['id' => $serialNumber->id])
        ->assertSeeHtml('x-bind:readonly="!$wire.edit"')
        ->assertDontSeeHtml('isEditing');
});
