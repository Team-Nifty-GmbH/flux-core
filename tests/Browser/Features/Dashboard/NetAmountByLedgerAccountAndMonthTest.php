<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Widgets\NetAmountByLedgerAccountAndMonth;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Widget;
use Livewire\Livewire;

beforeEach(function (): void {
    $address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
    ]);
    $paymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['is_default' => false]);
    $defaults = [
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => Language::factory()->create()->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create(['is_default' => true])->getKey(),
        'address_invoice_id' => $address->getKey(),
        'address_delivery_id' => $address->getKey(),
        'invoice_date' => now()->startOfMonth()->toDateString(),
        'is_locked' => false,
    ];

    foreach ([
        [OrderTypeEnum::Order, '8400', 'Revenue 19', 'revenue', 1234.5],
        [OrderTypeEnum::Purchase, '3400', 'Goods 19', 'expense', -678.9],
    ] as [$type, $number, $name, $ledgerType, $net]) {
        $order = Order::factory()->create(array_merge($defaults, [
            'order_type_id' => OrderType::factory()
                ->create(['order_type_enum' => $type, 'is_active' => true])
                ->getKey(),
            'invoice_number' => 'INV-' . $number,
        ]));

        OrderPosition::factory()->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'order_id' => $order->getKey(),
            'ledger_account_id' => LedgerAccount::factory()->create([
                'tenant_id' => $this->dbTenant->getKey(),
                'number' => $number,
                'name' => $name,
                'ledger_account_type_enum' => $ledgerType,
            ])->getKey(),
            'total_net_price' => $net,
            'is_free_text' => false,
            'is_alternative' => false,
        ]);
    }

    Widget::query()->create([
        'widgetable_type' => $this->user->getMorphClass(),
        'widgetable_id' => $this->user->getKey(),
        'component_name' => Livewire::new(NetAmountByLedgerAccountAndMonth::class)->getName(),
        'dashboard_component' => Dashboard::class,
        'width' => 4,
        'height' => 2,
    ]);
});

test('widget shows sales, switches to purchase and opens the positions of a cell', function (): void {
    $page = visit(route('dashboard'))
        ->assertNoSmoke()
        ->assertSee('8400 Revenue 19')
        ->assertDontSee('3400 Goods 19');

    $page->select('[wire\\:model\\.live="direction"]', 'purchase');
    waitForCondition($page, "() => document.body.innerText.includes('3400 Goods 19')");

    $page->assertDontSee('8400 Revenue 19')
        ->assertSee('678.90')
        ->assertDontSee('-678.90');

    $page->script(<<<'JS'
        () => Array.from(document.querySelectorAll('button'))
            .find((button) => button.getAttribute('x-on:click') === '$wire.show(row.id, month)'
                && button.offsetParent !== null)
            .click()
    JS);

    waitForCondition($page, "() => document.body.innerText.includes('INV-3400')", 12000);

    $page->assertSee('Net Amount By Ledger Account And Month')
        ->assertDontSee('INV-8400');
});
