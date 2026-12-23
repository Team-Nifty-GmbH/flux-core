<?php

use FluxErp\Actions\PaymentRun\CreatePaymentRun;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Enums\PaymentRunTypeEnum;
use FluxErp\Livewire\Accounting\DirectDebit;
use FluxErp\Livewire\Accounting\MoneyTransfer;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentRun;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\States\Order\PaymentState\InOpenPaymentRun;
use FluxErp\States\Order\PaymentState\Overpaid;
use FluxErp\States\Order\PaymentState\PartialPaid;
use Livewire\Livewire;

beforeEach(function (): void {
    $contact = Contact::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create();

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $paymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create([
            'is_active' => true,
            'is_direct_debit' => true,
            'requires_manual_transfer' => false,
        ]);

    $this->order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
});

test('renders successfully', function (): void {
    Livewire::test(MoneyTransfer::class)
        ->assertOk();
});

test('lists an overpaid sales invoice regardless of its payment type', function (): void {
    Order::query()
        ->whereKey($this->order->getKey())
        ->update([
            'invoice_number' => 'RE-OVERPAID',
            'total_gross_price' => 404.12,
            'balance' => -404.12,
            'payment_state' => Overpaid::$name,
        ]);

    $data = Livewire::test(MoneyTransfer::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting();

    expect(collect(data_get($data, 'data'))->pluck('id')->all())->toBe([$this->order->getKey()]);
});

test('does not list a partially paid sales invoice with an open balance', function (): void {
    Order::query()
        ->whereKey($this->order->getKey())
        ->update([
            'invoice_number' => 'RE-PARTIAL',
            'total_gross_price' => 404.12,
            'balance' => 100,
            'payment_state' => PartialPaid::$name,
        ]);

    $data = Livewire::test(MoneyTransfer::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting();

    expect(data_get($data, 'data'))->toBeEmpty();
});

test('an overpaid invoice moves into the payment run when the run is created', function (): void {
    Order::query()
        ->whereKey($this->order->getKey())
        ->update([
            'invoice_number' => 'RE-OVERPAID',
            'total_gross_price' => 404.12,
            'balance' => -404.12,
            'payment_state' => Overpaid::$name,
        ]);

    CreatePaymentRun::make([
        'payment_run_type_enum' => PaymentRunTypeEnum::MoneyTransfer,
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => -404.12],
        ],
    ])
        ->validate()
        ->execute();

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(InOpenPaymentRun::class);
});

test('the money transfer list contains supplier credit notes', function (): void {
    $purchaseType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Purchase,
        'is_active' => true,
        'is_hidden' => false,
    ]);
    $refundType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::PurchaseRefund,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $invoice = createPaymentRunOrder($purchaseType, '-500.00');
    $creditNote = createPaymentRunOrder($refundType, '200.00');

    Livewire::test(MoneyTransfer::class)
        ->assertSee($invoice->invoice_number)
        ->assertSee($creditNote->invoice_number);
});

test('an order type that is not owed to a supplier does not appear in the list', function (OrderTypeEnum $orderTypeEnum, string $balance): void {
    $orderType = OrderType::factory()->create([
        'order_type_enum' => $orderTypeEnum,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $order = createPaymentRunOrder($orderType, $balance);

    Livewire::test(MoneyTransfer::class)
        ->assertDontSee($order->invoice_number);
})->with([
    'a purchase invoice with a positive balance' => [OrderTypeEnum::Purchase, '500.00'],
    'a sales order with a positive balance' => [OrderTypeEnum::Order, '200.00'],
]);

test('lists a partially paid invoice for direct debit with its open balance', function (): void {
    Order::query()
        ->whereKey($this->order->getKey())
        ->update([
            'invoice_number' => 'RE-PARTIAL',
            'total_gross_price' => 404.12,
            'balance' => 100,
            'payment_state' => PartialPaid::$name,
        ]);

    $data = Livewire::test(DirectDebit::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting();

    expect(collect(data_get($data, 'data'))->pluck('id')->all())->toBe([$this->order->getKey()]);
});

test('lists a partially paid credit for money transfer', function (): void {
    Order::query()
        ->whereKey($this->order->getKey())
        ->update([
            'invoice_number' => 'RE-PARTIAL',
            'total_gross_price' => -404.12,
            'balance' => -100,
            'payment_state' => PartialPaid::$name,
        ]);

    $data = Livewire::test(MoneyTransfer::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting();

    expect(collect(data_get($data, 'data'))->pluck('id')->all())->toBe([$this->order->getKey()]);
});

test('does not list an invoice that is in an active payment run', function (): void {
    Order::query()
        ->whereKey($this->order->getKey())
        ->update([
            'invoice_number' => 'RE-PARTIAL',
            'total_gross_price' => 404.12,
            'balance' => 100,
            'payment_state' => PartialPaid::$name,
        ]);

    PaymentRun::query()
        ->create(['payment_run_type_enum' => 'direct_debit', 'state' => 'pending'])
        ->orders()
        ->attach($this->order->getKey(), ['amount' => 404.12]);

    $data = Livewire::test(DirectDebit::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting();

    expect(data_get($data, 'data'))->toBeEmpty();
});

test('lists an invoice whose collection in a payment run was booked', function (): void {
    Order::query()
        ->whereKey($this->order->getKey())
        ->update([
            'invoice_number' => 'RE-RETURNED',
            'total_gross_price' => 404.12,
            'balance' => 404.12,
        ]);

    PaymentRun::query()
        ->create(['payment_run_type_enum' => 'direct_debit', 'state' => 'pending'])
        ->orders()
        ->attach($this->order->getKey(), ['amount' => 404.12, 'is_settled' => true]);

    $data = Livewire::test(DirectDebit::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting();

    expect(collect(data_get($data, 'data'))->pluck('id')->all())->toBe([$this->order->getKey()]);
});
