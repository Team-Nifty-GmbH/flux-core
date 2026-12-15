<?php

use FluxErp\Actions\SerialNumber\UpdateSerialNumber;
use FluxErp\Models\Permission;
use FluxErp\Models\Product;
use FluxErp\Models\SerialNumber;
use FluxErp\Models\StockPosting;
use FluxErp\Models\Warehouse;

test('the new serial number dialog shows its title and closes on cancel', function (): void {
    $page = visit(route('products.serial-numbers'))
        ->assertNoSmoke();

    clickCreateButton($page);

    $page->assertSee(__('New Serial Number'));

    $page->script(<<<'JS'
        () => document.querySelector('[x-on\\:click*="$tsui.close.modal(\'create-serial-number-modal\')"]').click()
    JS);

    $page->assertScript(
        '!document.querySelector(\'[x-on\\\\:click*="create-serial-number-modal"]\')?.checkVisibility()'
    )
        ->assertNoJavascriptErrors();
});

test('the serial number page edits and saves without errors', function (): void {
    $serialNumber = SerialNumber::factory()->create(['serial_number' => 'SN-BROWSER-OLD']);
    StockPosting::factory()->create([
        'warehouse_id' => Warehouse::factory()->create()->getKey(),
        'product_id' => Product::factory()->create()->getKey(),
        'serial_number_id' => $serialNumber->getKey(),
        'posting' => 1,
    ]);
    Permission::findOrCreate('action.' . UpdateSerialNumber::name(), 'web');
    $this->user->givePermissionTo('action.' . UpdateSerialNumber::name());

    $page = visit(route('products.serial-numbers.id?', ['id' => $serialNumber->getKey()]))
        ->assertNoSmoke();

    $page->click('Edit');
    $page->assertScript('!document.querySelector(\'input[wire\\\\:model\\\\.blur="serialNumber.serial_number"]\').readOnly');

    $page->script(<<<'JS'
        () => {
            const input = document.querySelector('input[wire\\:model\\.blur="serialNumber.serial_number"]');
            input.value = 'SN-BROWSER-NEW';
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('blur'));
        }
    JS);

    $page->click('Save');
    $page->assertSee('Edit')
        ->assertNoJavascriptErrors();

    expect($serialNumber->refresh()->serial_number)->toBe('SN-BROWSER-NEW');
});

test('the product page shows the serial number switch', function (): void {
    $product = Product::factory()->create();

    visit(route('products.id', ['id' => $product->getKey()]))
        ->assertNoSmoke()
        ->assertScript('!!document.querySelector(\'[wire\\\\:model="product.has_serial_numbers"]\')')
        ->assertNoJavascriptErrors();
});
