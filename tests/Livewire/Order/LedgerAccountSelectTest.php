<?php

use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\DataTables\PurchaseInvoiceList;
use FluxErp\Livewire\Forms\OrderForm;
use FluxErp\Livewire\Order\OrderPositions;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use Livewire\Livewire;

function ledgerAccountsOfEveryType(array $types): void
{
    foreach ($types as $type) {
        LedgerAccount::factory()->create([
            'tenant_id' => test()->dbTenant->getKey(),
            'ledger_account_type_enum' => $type,
        ]);
    }
}

// runs the request the rendered select would send and returns the account types it offers
function offeredLedgerAccountTypes(string $html): array
{
    preg_match('/JSON\.parse\(\'((?:(?!\').)*ledger_account_type_enum(?:(?!\').)*)\'\)/', $html, $matches);
    $request = json_decode(json_decode('"' . $matches[1] . '"'), true);

    $ids = test()
        ->postJson($request['url'], $request['params'])
        ->assertOk()
        ->json('*.id');

    return LedgerAccount::query()
        ->whereKey($ids)
        ->pluck('ledger_account_type_enum')
        ->map(fn (LedgerAccountTypeEnum $type): string => $type->value)
        ->sort()
        ->values()
        ->all();
}

function orderPositionsOfOrderType(OrderTypeEnum $orderTypeEnum): string
{
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $paymentType = PaymentType::factory()
        ->hasAttached(test()->dbTenant, relationship: 'tenants')
        ->create();

    $order = Order::factory()->create([
        'currency_id' => Currency::factory()->create(['is_default' => true])->getKey(),
        'tenant_id' => test()->dbTenant->getKey(),
        'order_type_id' => OrderType::factory()->create(['order_type_enum' => $orderTypeEnum])->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'contact_id' => $contact->getKey(),
        'address_invoice_id' => $address->getKey(),
        'address_delivery_id' => $address->getKey(),
        'is_locked' => false,
    ]);

    $orderForm = new OrderForm(Livewire::new(OrderPositions::class), 'order');
    $orderForm->fill($order->fresh(['currency']));

    return Livewire::test(OrderPositions::class, ['order' => $orderForm])->html();
}

test('a purchase invoice position offers expense, revenue and asset accounts', function (): void {
    ledgerAccountsOfEveryType(LedgerAccountTypeEnum::cases());

    $html = Livewire::test(PurchaseInvoiceList::class)->html();

    expect(offeredLedgerAccountTypes($html))->toBe(['asset', 'expense', 'revenue']);
});

test('a purchase order position offers expense, revenue and asset accounts', function (): void {
    ledgerAccountsOfEveryType(LedgerAccountTypeEnum::cases());

    $html = orderPositionsOfOrderType(OrderTypeEnum::Purchase);

    expect(offeredLedgerAccountTypes($html))->toBe(['asset', 'expense', 'revenue']);
});

test('a purchase order shows the ledger account select when only asset accounts exist', function (): void {
    ledgerAccountsOfEveryType([LedgerAccountTypeEnum::Asset]);

    $html = orderPositionsOfOrderType(OrderTypeEnum::Purchase);

    expect(offeredLedgerAccountTypes($html))->toBe(['asset']);
});

test('a sales order position offers revenue accounts only', function (): void {
    ledgerAccountsOfEveryType(LedgerAccountTypeEnum::cases());

    $html = orderPositionsOfOrderType(OrderTypeEnum::Order);

    expect(offeredLedgerAccountTypes($html))->toBe(['revenue']);
});
