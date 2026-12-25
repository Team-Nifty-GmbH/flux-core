<?php

use FluxErp\Livewire\Order\Related\FixedAssets;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\FixedAsset;
use FluxErp\Models\Language;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use Livewire\Livewire;

test('lists only the fixed assets of the order with a link to them', function (): void {
    $contact = Contact::factory()->create();
    $order = Order::factory()->create([
        'address_invoice_id' => Address::factory()
            ->create(['contact_id' => $contact->getKey()])
            ->getKey(),
        'contact_id' => $contact->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => Language::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'order_type_id' => OrderType::factory()->create()->getKey(),
    ]);
    [$fixedAsset] = FixedAsset::factory()
        ->count(2)
        ->sequence(['order_id' => $order->getKey()], ['order_id' => null])
        ->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'ledger_account_id' => LedgerAccount::factory()
                ->create(['tenant_id' => $this->dbTenant->getKey()])
                ->getKey(),
            'depreciation_ledger_account_id' => LedgerAccount::factory()
                ->create(['tenant_id' => $this->dbTenant->getKey()])
                ->getKey(),
        ]);

    $rows = data_get(
        Livewire::test(FixedAssets::class, ['orderId' => $order->getKey()])
            ->call('loadData')
            ->assertOk()
            ->instance()
            ->getDataForTesting(),
        'data'
    );

    expect(array_column($rows, 'id'))->toBe([$fixedAsset->getKey()])
        ->and(data_get($rows, '0.href'))->toBe($fixedAsset->getUrl())
        ->and($order->fixedAssets()->pluck('id')->all())->toBe([$fixedAsset->getKey()]);
});
