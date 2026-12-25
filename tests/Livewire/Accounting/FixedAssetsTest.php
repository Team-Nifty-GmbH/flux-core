<?php

use FluxErp\Actions\FixedAsset\BookFixedAssetDepreciations;
use FluxErp\Actions\FixedAsset\CreateFixedAsset;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\Accounting\FixedAssets;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\FixedAsset;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->travelTo('2026-12-15');

    $this->contact = Contact::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create();
    $this->assetAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Asset,
    ]);
    $this->expenseAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);
});

function fixedAssetOrderPosition(OrderTypeEnum $orderTypeEnum): OrderPosition
{
    $order = Order::factory()->create([
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => $orderTypeEnum, 'is_active' => true])
            ->getKey(),
        'address_invoice_id' => Address::factory()
            ->create(['contact_id' => test()->contact->getKey(), 'is_main_address' => true])
            ->getKey(),
        'contact_id' => test()->contact->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached(test()->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => test()->dbTenant->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => test()->defaultLanguage->getKey(),
        'invoice_date' => '2026-03-20',
        'system_delivery_date' => '2026-03-18',
    ]);

    return OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => test()->dbTenant->getKey(),
        'ledger_account_id' => test()->assetAccount->getKey(),
        'name' => 'Delivery van',
        'total_net_price' => -36000,
    ]);
}

test('renders successfully', function (): void {
    Livewire::test(FixedAssets::class)
        ->assertOk();
});

test('edit resets the form and opens the modal', function (): void {
    Livewire::test(FixedAssets::class)
        ->call('edit')
        ->assertHasNoErrors()
        ->assertSet('fixedAsset.id', null)
        ->assertOpensModal('edit-fixed-asset-modal');
});

test('can create a fixed asset with its schedule', function (): void {
    Livewire::test(FixedAssets::class)
        ->call('edit')
        ->set('fixedAsset.name', 'Delivery van')
        ->set('fixedAsset.ledger_account_id', $this->assetAccount->getKey())
        ->set('fixedAsset.depreciation_ledger_account_id', $this->expenseAccount->getKey())
        ->set('fixedAsset.acquired_at', '2026-03-20')
        ->set('fixedAsset.acquisition_cost', 36000)
        ->set('fixedAsset.useful_life_months', 72)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    expect(FixedAsset::query()->sole()->depreciations()->count())->toBe(72);
});

test('prefills the form from a purchase order position', function (): void {
    $orderPosition = fixedAssetOrderPosition(OrderTypeEnum::Purchase);

    Livewire::test(FixedAssets::class)
        ->call('edit')
        ->set('fixedAsset.order_position_id', $orderPosition->getKey())
        ->call('changedOrderPosition', $orderPosition->getKey())
        ->assertSet('fixedAsset.order_id', $orderPosition->order_id)
        ->assertSet('fixedAsset.contact_id', $this->contact->getKey())
        ->assertSet('fixedAsset.ledger_account_id', $this->assetAccount->getKey())
        ->assertSet('fixedAsset.name', 'Delivery van')
        ->assertSet('fixedAsset.acquisition_cost', 36000.0)
        ->assertSet('fixedAsset.acquired_at', '2026-03-18');
});

test('points out fixed assets that already exist for the position', function (): void {
    $orderPosition = fixedAssetOrderPosition(OrderTypeEnum::Purchase);
    $component = Livewire::test(FixedAssets::class)
        ->call('edit')
        ->call('changedOrderPosition', $orderPosition->getKey())
        ->assertSet('existingFixedAssets', []);

    $fixedAsset = CreateFixedAsset::make([
        'order_id' => $orderPosition->order_id,
        'order_position_id' => $orderPosition->getKey(),
        'ledger_account_id' => $this->assetAccount->getKey(),
        'depreciation_ledger_account_id' => $this->expenseAccount->getKey(),
        'name' => 'Delivery van',
        'acquired_at' => '2026-03-20',
        'acquisition_cost' => 36000,
        'useful_life_months' => 72,
    ])
        ->validate()
        ->execute();

    $component->call('changedOrderPosition', $orderPosition->getKey())
        ->assertSet('existingFixedAssets', [[
            'name' => 'Delivery van',
            'url' => route('accounting.fixed-assets.id', ['id' => $fixedAsset->getKey()]),
        ]])
        ->call('edit')
        ->assertSet('existingFixedAssets', []);
});

test('rejects a position that no longer exists', function (): void {
    Livewire::test(FixedAssets::class)
        ->call('edit')
        ->call('changedOrderPosition', 999999)
        ->assertSet('fixedAsset.order_position_id', null)
        ->assertSet('fixedAsset.name', null);
});

test('rejects a position of a sales order', function (): void {
    $orderPosition = fixedAssetOrderPosition(OrderTypeEnum::Order);

    Livewire::test(FixedAssets::class)
        ->call('edit')
        ->set('fixedAsset.order_position_id', $orderPosition->getKey())
        ->call('changedOrderPosition', $orderPosition->getKey())
        ->assertSet('fixedAsset.order_position_id', null)
        ->assertSet('fixedAsset.name', null);
});

test('marks assets with booked depreciations so delete is hidden', function (): void {
    $bookedAsset = CreateFixedAsset::make([
        'ledger_account_id' => $this->assetAccount->getKey(),
        'depreciation_ledger_account_id' => $this->expenseAccount->getKey(),
        'name' => 'Booked van',
        'acquired_at' => '2026-03-20',
        'acquisition_cost' => 36000,
        'useful_life_months' => 72,
    ])
        ->validate()
        ->execute();
    BookFixedAssetDepreciations::make([
        'fixed_asset_id' => $bookedAsset->getKey(),
        'until' => '2026-03-31',
    ])
        ->validate()
        ->execute();
    $openAsset = CreateFixedAsset::make([
        'ledger_account_id' => $this->assetAccount->getKey(),
        'depreciation_ledger_account_id' => $this->expenseAccount->getKey(),
        'name' => 'Open van',
        'acquired_at' => '2026-03-20',
        'acquisition_cost' => 36000,
        'useful_life_months' => 72,
    ])
        ->validate()
        ->execute();

    $rows = collect(data_get(
        Livewire::test(FixedAssets::class)
            ->call('loadData')
            ->assertOk()
            ->instance()
            ->getDataForTesting(),
        'data'
    ))
        ->keyBy('id');

    expect(data_get($rows, $bookedAsset->getKey() . '.has_booked_depreciations'))->toBeTruthy()
        ->and(data_get($rows, $openAsset->getKey() . '.has_booked_depreciations'))->toBeFalsy();
});

test('can take over a fixed asset with its opening book value', function (): void {
    Livewire::test(FixedAssets::class)
        ->call('edit')
        ->assertSeeHtml('fixedAsset.opening_book_value')
        ->assertSeeHtml('fixedAsset.is_rounded_yearly')
        ->set('fixedAsset.name', 'Delivery van')
        ->set('fixedAsset.ledger_account_id', $this->assetAccount->getKey())
        ->set('fixedAsset.depreciation_ledger_account_id', $this->expenseAccount->getKey())
        ->set('fixedAsset.acquired_at', '2025-01-10')
        ->set('fixedAsset.externally_depreciated_until', '2025-12-31')
        ->set('fixedAsset.acquisition_cost', 36000)
        ->set('fixedAsset.opening_book_value', 29999)
        ->set('fixedAsset.useful_life_months', 72)
        ->set('fixedAsset.is_rounded_yearly', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $fixedAsset = FixedAsset::query()->sole();

    expect($fixedAsset->book_value)->toEqual(29999)
        ->and($fixedAsset->is_rounded_yearly)->toBeTrue()
        ->and($fixedAsset->depreciations()->count())->toBe(60);
});

test('offers the order and invoice number of the purchase order as columns', function (): void {
    $order = fixedAssetOrderPosition(OrderTypeEnum::Purchase)->order;
    $order->forceFill(['invoice_number' => 'RE-4711'])->saveQuietly();
    CreateFixedAsset::make([
        'order_id' => $order->getKey(),
        'ledger_account_id' => $this->assetAccount->getKey(),
        'depreciation_ledger_account_id' => $this->expenseAccount->getKey(),
        'name' => 'Delivery van',
        'acquired_at' => '2026-03-20',
        'acquisition_cost' => 36000,
        'useful_life_months' => 72,
    ])
        ->validate()
        ->execute();

    $component = Livewire::test(FixedAssets::class);
    $offered = array_column($component->instance()->loadRelation(relationName: 'order')['cols'], 'slug');
    $row = data_get(
        $component->set('enabledCols', ['name', 'order.order_number', 'order.invoice_number'])
            ->call('loadData')
            ->instance()
            ->getDataForTesting(),
        'data.0'
    );

    expect($offered)->toContain('order.order_number', 'order.invoice_number')
        ->and(json_encode($row))->toContain('RE-4711')
        ->toContain($order->order_number);
});
