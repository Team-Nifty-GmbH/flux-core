<?php

use FluxErp\Actions\OrderPosition\UpdateOrderPosition;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Lot;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Permission;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\StorageArea;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;

test('a purchase order position offers storage area and lot for its goods receipt', function (): void {
    $warehouse = Warehouse::factory()->create(['is_default' => true, 'requires_storage_area' => true]);
    $storageArea = StorageArea::factory()->create([
        'warehouse_id' => $warehouse->getKey(),
        'name' => 'Regal Browser',
    ]);
    $product = Product::factory()->create(['is_lot_tracked' => true]);
    Lot::factory()->create(['product_id' => $product->getKey(), 'lot_number' => 'LOT-BROWSER']);

    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);
    $paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create();

    $order = Order::factory()->create([
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Purchase,
            'is_active' => true,
            'is_hidden' => false,
        ])->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_locked' => false,
    ]);

    $position = OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product->getKey(),
        'warehouse_id' => $warehouse->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'vat_rate_id' => VatRate::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'name' => 'Position With Receipt',
        'amount' => 1,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'total_net_price' => 100,
        'total_gross_price' => 119,
    ]);

    Permission::findOrCreate('action.' . UpdateOrderPosition::name(), 'web');
    $this->user->givePermissionTo('action.' . UpdateOrderPosition::name());

    $page = visit(route('orders.id', ['id' => $order->getKey()]))
        ->assertNoSmoke();

    waitForDataTable($page);

    $page->script(<<<'JS'
        () => {
            const button = document.querySelector('[wire\\:click*="editOrderPosition"]');
            if (! button) throw new Error('Edit order position button not found');
            button.click();
        }
    JS);

    waitForCondition($page, <<<'JS'
        () => document.querySelector('#order-position-storage-area-id')?.checkVisibility()
            && document.querySelector('#order-position-lot-id')?.checkVisibility()
    JS);

    $page->script(<<<'JS'
        () => document.querySelector('#order-position-storage-area-id [dusk="tallstackui_select_open_close"]').click()
    JS);
    waitForCondition($page, <<<'JS'
        () => Array.from(document.querySelectorAll('[dusk="tallstackui_select_options"] li'))
            .some((li) => li.textContent.includes('Regal Browser'))
    JS);
    $page->script(<<<'JS'
        () => Array.from(document.querySelectorAll('[dusk="tallstackui_select_options"] li'))
            .find((li) => li.textContent.includes('Regal Browser'))
            .click()
    JS);

    $page->script(<<<'JS'
        () => document.querySelector('#order-position-lot-id [dusk="tallstackui_select_open_close"]').click()
    JS);
    waitForCondition($page, <<<'JS'
        () => Array.from(document.querySelectorAll('[dusk="tallstackui_select_options"] li'))
            .some((li) => li.textContent.includes('LOT-BROWSER'))
    JS);
    $page->script(<<<'JS'
        () => Array.from(document.querySelectorAll('[dusk="tallstackui_select_options"] li'))
            .find((li) => li.textContent.includes('LOT-BROWSER'))
            .click()
    JS);

    $page->script(<<<'JS'
        () => Array.from(document.querySelectorAll('[x-on\\:click*="addOrderPosition"]'))
            .find((button) => button.checkVisibility())
            .click()
    JS);
    waitForCondition($page, <<<'JS'
        () => ! document.querySelector('#order-position-lot-id')?.checkVisibility()
    JS);

    $page->assertNoJavascriptErrors();

    expect($position->refresh()->storage_area_id)->toBe($storageArea->getKey())
        ->and($position->lot_id)->toBe(Lot::query()->where('lot_number', 'LOT-BROWSER')->value('id'));
});
