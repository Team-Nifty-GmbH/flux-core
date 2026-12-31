<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;

test('toggling the order lock updates the position edit button without a reload', function (): void {
    Warehouse::factory()->create(['is_default' => true]);

    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey(), 'is_main_address' => true]);
    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Purchase,
        'is_active' => true,
        'is_hidden' => false,
    ]);
    $paymentType = PaymentType::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();
    $reduced = VatRate::factory()->create(['name' => 'Reduced', 'rate_percentage' => 0.07, 'is_tax_exemption' => false]);
    $exempt = VatRate::factory()->create(['name' => 'Exempt', 'rate_percentage' => 0, 'is_tax_exemption' => true]);

    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $exempt->getKey(),
        'invoice_number' => 'LOCK-1',
        'invoice_date' => now(),
        'is_locked' => true,
    ]);

    $position = OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'vat_rate_id' => $reduced->getKey(),
        'vat_rate_percentage' => 0.07,
        'tenant_id' => $this->dbTenant->getKey(),
        'product_id' => Product::factory()->create(['vat_rate_id' => $reduced->getKey()])->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'warehouse_id' => Warehouse::default()->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'is_net' => true,
        'name' => 'Locked Position',
        'amount' => 1,
        'discount_percentage' => null,
        'unit_net_price' => 100,
        'unit_gross_price' => 107,
        'total_net_price' => -100,
        'total_gross_price' => -107,
        'vat_price' => -7,
    ]);

    $order->refresh()->calculatePrices()->save();

    $page = visit(route('orders.id', ['id' => $order->getKey()]))
        ->assertNoSmoke();
    waitForDataTable($page);

    $hasEditButton = <<<'JS'
        !! document.querySelector('[wire\\:click*="editOrderPosition(record.id)"]')
    JS;
    $toggleLock = <<<'JS'
        () => {
            const lock = document.querySelector('[wire\\:click="toggleLock()"]');
            Livewire.find(lock.closest('[wire\\:id]').getAttribute('wire:id')).call('toggleLock');
        }
    JS;

    $page->assertScript($hasEditButton, false);

    $page->script($toggleLock);
    waitForCondition($page, "() => {$hasEditButton}");

    $page->script(<<<'JS'
        () => document.querySelector('[wire\\:click*="editOrderPosition(record.id)"]').click()
    JS);
    waitForCondition($page, <<<'JS'
        () => [...document.querySelectorAll('button')].some(
            (button) => button.getAttribute('x-on:click')?.includes('$wire.addOrderPosition()') && button.offsetParent,
        )
    JS);
    $page->script(<<<'JS'
        () => [...document.querySelectorAll('button')]
            .find((button) => button.getAttribute('x-on:click')?.includes('$wire.addOrderPosition()') && button.offsetParent)
            .click()
    JS);
    waitForCondition($page, <<<'JS'
        () => ! document.querySelector('#order-position-activities')?.offsetParent
    JS);

    // The order recalculates its totals in a request of its own after the position is saved
    waitForCondition($page, <<<'JS'
        () => {
            const lock = document.querySelector('[wire\\:click="toggleLock()"]');
            const order = Livewire.find(lock.closest('[wire\\:id]').getAttribute('wire:id'));

            return Number(order.get('order.total_gross_price')) === -100;
        }
    JS, 15000);

    expect($position->refresh()->vat_rate_id)->toBe($exempt->getKey())
        ->and($order->refresh()->total_gross_price)->toEqual(-100);

    $page->script($toggleLock);
    waitForCondition($page, "() => ! ({$hasEditButton})");

    $page->assertNoJavascriptErrors();
});
