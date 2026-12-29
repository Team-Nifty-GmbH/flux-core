<?php

use FluxErp\Actions\FixedAsset\CreateFixedAsset;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\Accounting\FixedAsset;
use FluxErp\Livewire\Accounting\FixedAssetLedgerBookings;
use FluxErp\Livewire\DataTables\FixedAssetDepreciationList;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Permission;
use FluxErp\Models\PriceList;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->travelTo('2026-12-15');

    $this->fixedAsset = CreateFixedAsset::make([
        'ledger_account_id' => LedgerAccount::factory()->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'ledger_account_type_enum' => LedgerAccountTypeEnum::Asset,
        ])->getKey(),
        'depreciation_ledger_account_id' => LedgerAccount::factory()->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
        ])->getKey(),
        'name' => 'Delivery van',
        'acquired_at' => '2026-03-20',
        'acquisition_cost' => 36000,
        'useful_life_months' => 72,
    ])
        ->validate()
        ->execute();
});

function linkableFixedAssetOrder(): Order
{
    $contact = Contact::factory()->create();

    return Order::factory()->create([
        'address_invoice_id' => Address::factory()
            ->create(['contact_id' => $contact->getKey()])
            ->getKey(),
        'contact_id' => $contact->getKey(),
        'tenant_id' => test()->dbTenant->getKey(),
        'language_id' => Language::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Purchase])
            ->getKey(),
    ]);
}

test('renders every tab', function (string $tab): void {
    Livewire::withQueryParams(['tab' => $tab])
        ->test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->assertOk()
        ->assertSet('fixedAsset.name', 'Delivery van');
})->with(['fixed-asset.general', 'fixed-asset.depreciations', 'fixed-asset.bookings']);

test('books, reverses and lists the depreciations', function (): void {
    $this->travelTo('2026-05-15');

    Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->call('book')
        ->assertHasNoErrors()
        ->assertSet('fixedAsset.book_value', 35000.0);

    $bookings = Livewire::test(
        FixedAssetLedgerBookings::class,
        ['fixedAssetId' => $this->fixedAsset->getKey()]
    )
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting();
    $depreciations = Livewire::test(
        FixedAssetDepreciationList::class,
        ['fixedAssetId' => $this->fixedAsset->getKey()]
    )
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting();

    expect(data_get($bookings, 'data'))->toHaveCount(2)
        ->and(data_get($depreciations, 'data.0.status.raw'))->toBe('Booked')
        ->and(data_get($depreciations, 'data.2.status.raw'))->toBe('Open');

    Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->set('reverseFrom', '2026-04-01')
        ->call('reverse')
        ->assertHasNoErrors()
        ->assertSet('fixedAsset.book_value', 35500.0);
});

test('saves changes to the fixed asset', function (): void {
    Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->set('fixedAsset.name', 'Renamed van')
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->fixedAsset->refresh()->name)->toBe('Renamed van');
});

test('marks the months depreciated elsewhere in the schedule', function (): void {
    Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->set('fixedAsset.externally_depreciated_until', '2026-04-30')
        ->call('save')
        ->assertHasNoErrors();

    $depreciations = Livewire::test(
        FixedAssetDepreciationList::class,
        ['fixedAssetId' => $this->fixedAsset->getKey()]
    )
        ->call('loadData')
        ->instance()
        ->getDataForTesting();

    expect(data_get($depreciations, 'data.1.status.raw'))->toBe('Depreciated Elsewhere')
        ->and($this->fixedAsset->refresh()->book_value)->toEqual(35000);
});

test('disposes the fixed asset and reverts the disposal', function (): void {
    $disposalAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);

    $component = Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->set('disposedAt', '2026-04-10')
        ->set('disposalLedgerAccountId', $disposalAccount->getKey())
        ->call('dispose')
        ->assertHasNoErrors()
        ->assertSet(
            'fixedAsset.disposed_at',
            fn (?string $value): bool => str_starts_with((string) $value, '2026-04-10')
        )
        ->assertSet('fixedAsset.book_value', 0.0);

    $bookings = Livewire::test(
        FixedAssetLedgerBookings::class,
        ['fixedAssetId' => $this->fixedAsset->getKey()]
    )
        ->call('loadData')
        ->instance()
        ->getDataForTesting();
    $depreciations = Livewire::test(
        FixedAssetDepreciationList::class,
        ['fixedAssetId' => $this->fixedAsset->getKey()]
    )
        ->call('loadData')
        ->instance()
        ->getDataForTesting();

    expect(data_get($bookings, 'data'))->toHaveCount(3)
        ->and(data_get($depreciations, 'data.2.status.raw'))->toBe('Disposed');

    $component->call('revertDisposal')
        ->assertHasNoErrors()
        ->assertSet('fixedAsset.disposed_at', null)
        ->assertSet('fixedAsset.book_value', 35500.0);
});

test('knows whether depreciations are booked so delete and reverse are shown accordingly', function (): void {
    $this->travelTo('2026-05-15');

    Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->assertSet('hasBookedDepreciations', false)
        ->call('book')
        ->assertSet('hasBookedDepreciations', true)
        ->set('reverseFrom', '2026-03-01')
        ->call('reverse')
        ->assertSet('hasBookedDepreciations', false);
});

test('edits and clears the opening book value', function (): void {
    Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->set('fixedAsset.opening_book_value', 34000)
        ->call('save')
        ->assertHasErrors('fixedAsset.opening_book_value');

    expect($this->fixedAsset->refresh()->opening_book_value)->toBeNull();

    $component = Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->set('fixedAsset.opening_book_value', 34000)
        ->set('fixedAsset.externally_depreciated_until', '2026-04-30')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->fixedAsset->refresh()->opening_book_value)->toEqual(34000)
        ->and($this->fixedAsset->book_value)->toEqual(34000);

    $component->set('fixedAsset.opening_book_value', '')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->fixedAsset->refresh()->opening_book_value)->toBeNull()
        ->and($this->fixedAsset->book_value)->toEqual(35000);
});

test('links, changes and removes the purchase order', function (): void {
    $order = linkableFixedAssetOrder();
    $orderPosition = OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
    $this->fixedAsset->update([
        'order_id' => $order->getKey(),
        'order_position_id' => $orderPosition->getKey(),
    ]);

    $component = Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->set('fixedAsset.name', 'Renamed van')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->fixedAsset->refresh()->order_position_id)->toBe($orderPosition->getKey());

    $otherOrder = linkableFixedAssetOrder();
    $component->set('fixedAsset.order_id', $otherOrder->getKey())
        ->call('save')
        ->assertHasNoErrors();

    expect($this->fixedAsset->refresh()->order_id)->toBe($otherOrder->getKey())
        ->and($this->fixedAsset->order_position_id)->toBeNull();

    $component->set('fixedAsset.order_id', null)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->fixedAsset->refresh()->order_id)->toBeNull();
});

test('links the purchase order of a disposed fixed asset', function (): void {
    $order = linkableFixedAssetOrder();

    Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])
        ->set('disposedAt', '2026-04-10')
        ->set('disposalLedgerAccountId', $this->fixedAsset->depreciation_ledger_account_id)
        ->call('dispose')
        ->assertHasNoErrors()
        ->set('fixedAsset.order_id', $order->getKey())
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->fixedAsset->refresh()->order_id)->toBe($order->getKey())
        ->and($this->fixedAsset->book_value)->toEqual(0);
});

test('only links to the order for users who may open orders', function (): void {
    $permission = Permission::findOrCreate(route_to_permission('orders.id', false), 'web');
    $orderUrl = route('orders.id', ['id' => ':id']);
    $html = fn (): string => Livewire::test(
        FixedAsset::class,
        ['id' => $this->fixedAsset->getKey()]
    )
        ->html();

    expect($html())->toContain('fixedAsset.order_id')
        ->not->toContain($orderUrl);

    $this->user->givePermissionTo($permission);

    expect($html())->toContain($orderUrl);
});

test('booking until today asks for confirmation first', function (): void {
    $bookButton = Str::of(
        Livewire::test(FixedAsset::class, ['id' => $this->fixedAsset->getKey()])->html()
    )
        ->explode('<button')
        ->map(fn (string $button) => Str::before($button, '</button>'))
        ->first(fn (string $button) => str_contains($button, 'wire:click="book()"'));

    expect($bookButton)->toContain('wire:flux-confirm.type.warning=');
});
