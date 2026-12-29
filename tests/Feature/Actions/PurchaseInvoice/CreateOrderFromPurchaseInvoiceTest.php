<?php

use FluxErp\Actions\PurchaseInvoice\CreateOrderFromPurchaseInvoice;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Warehouse::factory()->create(['is_default' => true]);

    $this->contact = Contact::factory()->create();
    $this->address = Address::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $this->currency = Currency::factory()->create(['is_default' => true]);
    $this->paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create(['requires_manual_transfer' => false]);
    $this->priceList = PriceList::factory()->create();
    $this->vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $this->orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Purchase,
        'is_active' => true,
    ]);

    $this->createPurchaseInvoice = function (float $total = 119): PurchaseInvoice {
        $purchaseInvoice = PurchaseInvoice::factory()->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->getKey(),
            'currency_id' => $this->currency->getKey(),
            'payment_type_id' => $this->paymentType->getKey(),
            'order_type_id' => $this->orderType->getKey(),
            'invoice_number' => 'RE-' . fake()->unique()->numberBetween(1000, 9999),
            'invoice_date' => '2026-08-01',
            'payment_target_date' => '2026-08-31',
            'payment_discount_target_date' => null,
            'payment_discount_percent' => null,
            'total_gross_price' => $total,
            'is_net' => false,
            'order_id' => null,
        ]);

        $purchaseInvoice
            ->addMedia(UploadedFile::fake()->image('invoice.jpg'))
            ->toMediaCollection('purchase_invoice');

        $purchaseInvoice->purchaseInvoicePositions()->create([
            'name' => 'Monthly plan',
            'amount' => 1,
            'unit_price' => $total,
            'total_price' => $total,
            'vat_rate_id' => $this->vatRate->getKey(),
        ]);

        return $purchaseInvoice->refresh();
    };

    $this->createOrder = function (float $total = 119, array $attributes = []): Order {
        $order = Order::factory()->create(array_merge([
            'order_type_id' => $this->orderType->getKey(),
            'address_invoice_id' => $this->address->getKey(),
            'contact_id' => $this->contact->getKey(),
            'payment_type_id' => $this->paymentType->getKey(),
            'price_list_id' => $this->priceList->getKey(),
            'tenant_id' => $this->dbTenant->getKey(),
            'currency_id' => $this->currency->getKey(),
            'language_id' => $this->defaultLanguage->getKey(),
            'invoice_number' => null,
            'total_gross_price' => $total,
            'is_locked' => false,
        ], $attributes));

        OrderPosition::factory()->create([
            'order_id' => $order->getKey(),
            'tenant_id' => $this->dbTenant->getKey(),
            'vat_rate_id' => $this->vatRate->getKey(),
            'name' => 'Planned rate',
            'amount' => 1,
            'unit_net_price' => 100,
            'is_free_text' => false,
            'is_alternative' => false,
        ]);

        return $order->refresh();
    };
});

test('finishing without a chosen order creates a new one', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();

    $order = CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate()
        ->execute();

    expect($order->invoice_number)->toBe($purchaseInvoice->invoice_number)
        ->and($purchaseInvoice->refresh()->order_id)->toBe($order->getKey());
});

test('an invoice without a currency takes the currency of its contact', function (): void {
    $contactCurrency = Currency::factory()->create(['is_default' => false]);
    $this->contact->update(['currency_id' => $contactCurrency->getKey()]);
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $purchaseInvoice->update(['currency_id' => null]);

    $order = CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate()
        ->execute();

    expect($order->currency_id)->toBe($contactCurrency->getKey())
        ->and($purchaseInvoice->refresh()->currency_id)->toBe($contactCurrency->getKey());
});

test('an invoice without a currency whose contact has none takes the default currency', function (): void {
    $this->contact->update(['currency_id' => null]);
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $purchaseInvoice->update(['currency_id' => null]);

    $order = CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate()
        ->execute();

    expect($order->currency_id)->toBe($this->currency->getKey());
});

test('finishing onto a chosen order reuses it instead of creating another', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $existing = ($this->createOrder)();
    $countBefore = Order::query()->count();

    $order = CreateOrderFromPurchaseInvoice::make([
        'id' => $purchaseInvoice->getKey(),
        'order_id' => $existing->getKey(),
    ])
        ->validate()
        ->execute();

    expect($order->getKey())->toBe($existing->getKey())
        ->and(Order::query()->count())->toBe($countBefore)
        ->and($order->invoice_number)->toBe($purchaseInvoice->invoice_number)
        ->and($purchaseInvoice->refresh()->order_id)->toBe($existing->getKey());
});

test('the positions of the chosen order are replaced by the invoice positions', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $existing = ($this->createOrder)();

    $order = CreateOrderFromPurchaseInvoice::make([
        'id' => $purchaseInvoice->getKey(),
        'order_id' => $existing->getKey(),
    ])
        ->validate()
        ->execute();

    $positions = $order->orderPositions()->pluck('name');

    expect($order->getKey())->toBe($existing->getKey())
        ->and($positions)->toHaveCount(1)
        ->and($positions->first())->toBe('Monthly plan');
});

test('the invoice document moves to the chosen order', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $existing = ($this->createOrder)();

    $order = CreateOrderFromPurchaseInvoice::make([
        'id' => $purchaseInvoice->getKey(),
        'order_id' => $existing->getKey(),
    ])
        ->validate()
        ->execute();

    expect($order->getKey())->toBe($existing->getKey())
        ->and($order->getMedia('invoice'))->toHaveCount(1);
});

test('an already invoiced order cannot be chosen', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $existing = ($this->createOrder)(119, ['invoice_number' => 'RE-EXISTING']);

    expect(fn () => CreateOrderFromPurchaseInvoice::make([
        'id' => $purchaseInvoice->getKey(),
        'order_id' => $existing->getKey(),
    ])->validate()->execute())->toThrow(ValidationException::class);
});

test('a locked order cannot be chosen', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $existing = ($this->createOrder)(119, ['is_locked' => true]);

    expect(fn () => CreateOrderFromPurchaseInvoice::make([
        'id' => $purchaseInvoice->getKey(),
        'order_id' => $existing->getKey(),
    ])->validate()->execute())->toThrow(ValidationException::class);
});

test('an order of another contact cannot be chosen', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $existing = ($this->createOrder)(119, [
        'contact_id' => Contact::factory()->create()->getKey(),
    ]);

    expect(fn () => CreateOrderFromPurchaseInvoice::make([
        'id' => $purchaseInvoice->getKey(),
        'order_id' => $existing->getKey(),
    ])->validate()->execute())->toThrow(ValidationException::class);
});

test('an invoice without cash discount does not take one from the contact or payment type', function (): void {
    $this->contact->update(['discount_days' => 40, 'discount_percent' => 0.03]);
    $this->paymentType->update(['payment_discount_target' => 40, 'payment_discount_percentage' => 0.05]);
    $purchaseInvoice = ($this->createPurchaseInvoice)();

    $order = CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate()
        ->execute();

    expect($order->payment_discount_target)->toBe(0)
        ->and((float) $order->payment_discount_percent)->toBe(0.0);
});

test('the cash discount of the invoice is taken over', function (): void {
    $this->contact->update(['discount_days' => 40, 'discount_percent' => 0.03]);
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $purchaseInvoice->update([
        'payment_discount_target_date' => '2026-08-11',
        'payment_discount_percent' => 0.02,
    ]);

    $order = CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate()
        ->execute();

    expect($order->payment_discount_target)->toBe(10)
        ->and((float) $order->payment_discount_percent)->toBe(0.02);
});

test('a net invoice position without vat rate is reported instead of crashing', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)(300);
    $purchaseInvoice->update(['is_net' => true]);
    $purchaseInvoice->purchaseInvoicePositions()->update(['vat_rate_id' => null]);
    $countBefore = Order::query()->count();

    try {
        CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
            ->validate()
            ->execute();
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors ?? [])->toHaveKey('purchase_invoice_positions.0.vat_rate_id')
        ->and(Order::query()->count())->toBe($countBefore);
});

test('a position without vat rate counts as net in the total gross price', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)(300);
    $purchaseInvoice->update(['is_net' => true]);
    $purchaseInvoice->purchaseInvoicePositions()->update(['vat_rate_id' => null]);

    expect(bcround($purchaseInvoice->refresh()->calculateTotalGrossPrice(), 2))->toBe('300.00');
});

test('a position on a deleted vat rate keeps its tax in the total gross price', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)(100);
    $purchaseInvoice->update(['is_net' => true]);
    $this->vatRate->delete();

    expect(bcround($purchaseInvoice->refresh()->calculateTotalGrossPrice(), 2))->toBe('119.00');
});

test('a position on a deleted vat rate is reported instead of finishing', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)(100);
    $purchaseInvoice->update(['is_net' => true, 'total_gross_price' => 119]);
    $this->vatRate->delete();
    $countBefore = Order::query()->count();

    try {
        CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
            ->validate()
            ->execute();
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors ?? [])->toHaveKey('purchase_invoice_positions.0.vat_rate_id')
        ->and(Order::query()->count())->toBe($countBefore);
});

test('the order takes the position total of the invoice when the unit price does not add up', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)(42.91);
    $purchaseInvoice->purchaseInvoicePositions()->delete();
    $purchaseInvoice->purchaseInvoicePositions()->createMany([
        [
            'name' => 'MultiSIM',
            'amount' => 3,
            'unit_price' => 19.992,
            'total_price' => 19.992,
            'vat_rate_id' => $this->vatRate->getKey(),
        ],
        [
            'name' => 'Incoming calls',
            'amount' => 240,
            'unit_price' => 2.7608,
            'total_price' => 2.7608,
            'vat_rate_id' => $this->vatRate->getKey(),
        ],
        [
            'name' => 'Discount',
            'amount' => -1,
            'unit_price' => 32.011,
            'total_price' => -32.011,
            'vat_rate_id' => $this->vatRate->getKey(),
        ],
        [
            'name' => 'Monthly plan',
            'amount' => 1,
            'unit_price' => 52.1682,
            'total_price' => 52.1682,
            'vat_rate_id' => $this->vatRate->getKey(),
        ],
    ]);

    $order = CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate()
        ->execute();

    expect(bcround(bcmul($order->total_gross_price, -1), 2))->toBe('42.91')
        ->and(bcround(bcmul($order->orderPositions()->where('name', 'MultiSIM')->value('total_gross_price'), -1), 2))
        ->toBe('19.99');
});

test('a net invoice is finished whether its supplier rounds the tax per vat rate or once', function (float $gross): void {
    $reducedVatRate = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $purchaseInvoice = ($this->createPurchaseInvoice)(440.93);
    $purchaseInvoice->update(['is_net' => true, 'total_gross_price' => $gross]);
    $purchaseInvoice->purchaseInvoicePositions()->update(['vat_rate_id' => $reducedVatRate->getKey()]);
    $purchaseInvoice->purchaseInvoicePositions()->create([
        'name' => 'Deposit returned',
        'amount' => -3,
        'unit_price' => 3.86,
        'total_price' => -11.58,
        'vat_rate_id' => $this->vatRate->getKey(),
    ]);

    $order = CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate()
        ->execute();

    expect(bcround(bcmul($order->total_gross_price, -1), 2))->toBe('458.02');
})->with([
    'per vat rate' => 458.02,
    'once' => 458.01,
]);

test('a net invoice whose gross matches neither rounding is refused', function (float $gross): void {
    $reducedVatRate = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $purchaseInvoice = ($this->createPurchaseInvoice)(440.93);
    $purchaseInvoice->update(['is_net' => true, 'total_gross_price' => $gross]);
    $purchaseInvoice->purchaseInvoicePositions()->update(['vat_rate_id' => $reducedVatRate->getKey()]);
    $purchaseInvoice->purchaseInvoicePositions()->create([
        'name' => 'Deposit returned',
        'amount' => -3,
        'unit_price' => 3.86,
        'total_price' => -11.58,
        'vat_rate_id' => $this->vatRate->getKey(),
    ]);

    CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate();
})->with([458.00, 458.03])->throws(ValidationException::class, 'must match the sum');

test('a manual transfer invoice with a foreign bank account creates the order and the bank connection', function (): void {
    $this->paymentType->update(['requires_manual_transfer' => true]);
    $us = Country::query()->where('iso_alpha2', 'US')->first()
        ?? Country::factory()->create([
            'iso_alpha2' => 'US',
            'language_id' => $this->defaultLanguage->getKey(),
            'currency_id' => $this->currency->getKey(),
        ]);
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $purchaseInvoice->update([
        'iban' => null,
        'account_number' => '123456789',
        'bank_code' => '026009593',
        'bank_country_id' => $us->getKey(),
        'bic' => 'CHASUS33',
    ]);

    $order = CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate()
        ->execute();

    expect($order)
        ->account_number->toBe('123456789')
        ->bank_code->toBe('026009593')
        ->bank_country_id->toBe($us->getKey())
        ->and(ContactBankConnection::query()->where('contact_id', $this->contact->getKey())->sole())
        ->account_number->toBe('123456789')
        ->bank_code->toBe('026009593')
        ->bank_country_id->toBe($us->getKey())
        ->bic->toBe('CHASUS33')
        ->iban->toBeNull();

    // the second invoice of the same account must not create another connection
    $second = ($this->createPurchaseInvoice)();
    $second->update([
        'iban' => null,
        'account_number' => '123456789',
        'bank_code' => '026009593',
        'bank_country_id' => $us->getKey(),
        'bic' => 'CHASUS33',
    ]);

    CreateOrderFromPurchaseInvoice::make(['id' => $second->getKey()])
        ->validate()
        ->execute();

    expect(ContactBankConnection::query()->where('contact_id', $this->contact->getKey())->count())->toBe(1);
});

test('a manual transfer invoice without any bank account is rejected', function (): void {
    $this->paymentType->update(['requires_manual_transfer' => true]);
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $purchaseInvoice->update(['iban' => null, 'account_number' => null]);

    expect(fn () => CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])->validate())
        ->toThrow(ValidationException::class, 'IBAN');
});

test('an iban invoice with a bank country but no bank code creates the order', function (): void {
    $this->paymentType->update(['requires_manual_transfer' => true]);
    $de = Country::query()->where('iso_alpha2', 'DE')->first()
        ?? Country::factory()->create([
            'iso_alpha2' => 'DE',
            'language_id' => $this->defaultLanguage->getKey(),
            'currency_id' => $this->currency->getKey(),
        ]);
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $purchaseInvoice->update([
        'iban' => 'DE89370400440532013000',
        'account_number' => null,
        'bank_code' => null,
        'bank_country_id' => $de->getKey(),
    ]);

    $order = CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate()
        ->execute();

    expect($order->iban)->toBe('DE89370400440532013000')
        ->and(ContactBankConnection::query()->where('contact_id', $this->contact->getKey())->sole()->iban)
        ->toBe('DE89370400440532013000');
});

test('a sales order type is refused', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $salesOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $countBefore = Order::query()->count();

    expect(fn () => CreateOrderFromPurchaseInvoice::make([
        'id' => $purchaseInvoice->getKey(),
        'order_type_id' => $salesOrderType->getKey(),
    ])->validate()->execute())
        ->toThrow(ValidationException::class, 'The selected Order Type ID is invalid.');

    expect(Order::query()->count())->toBe($countBefore)
        ->and($purchaseInvoice->refresh()->order_id)->toBeNull();
});

test('an inactive purchase order type is refused', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $this->orderType->update(['is_active' => false]);
    $countBefore = Order::query()->count();

    expect(fn () => CreateOrderFromPurchaseInvoice::make(['id' => $purchaseInvoice->getKey()])
        ->validate()
        ->execute())
        ->toThrow(ValidationException::class, 'The selected Order Type ID is invalid.');

    expect(Order::query()->count())->toBe($countBefore)
        ->and($purchaseInvoice->refresh()->order_id)->toBeNull();
});

test('every purchase order type is accepted', function (OrderTypeEnum $orderTypeEnum): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $orderType = OrderType::factory()->create([
        'order_type_enum' => $orderTypeEnum,
        'is_active' => true,
    ]);

    $order = CreateOrderFromPurchaseInvoice::make([
        'id' => $purchaseInvoice->getKey(),
        'order_type_id' => $orderType->getKey(),
    ])
        ->validate()
        ->execute();

    expect($order->order_type_id)->toBe($orderType->getKey())
        ->and($purchaseInvoice->refresh()->order_id)->toBe($order->getKey());
})->with([
    OrderTypeEnum::Purchase,
    OrderTypeEnum::PurchaseRefund,
    OrderTypeEnum::PurchaseSubscription,
]);

test('a chosen order with a sales order type cannot be chosen', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $existing = ($this->createOrder)(119, [
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
    ]);

    expect(fn () => CreateOrderFromPurchaseInvoice::make([
        'id' => $purchaseInvoice->getKey(),
        'order_id' => $existing->getKey(),
    ])->validate()->execute())
        ->toThrow(ValidationException::class, 'The order must be a purchase order.');

    expect($existing->refresh()->invoice_number)->toBeNull()
        ->and($purchaseInvoice->refresh()->order_id)->toBeNull();
});

test('every failed check of a chosen order is reported at once', function (): void {
    $purchaseInvoice = ($this->createPurchaseInvoice)();
    $existing = ($this->createOrder)(119, [
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'invoice_number' => 'RE-1',
    ]);

    try {
        CreateOrderFromPurchaseInvoice::make([
            'id' => $purchaseInvoice->getKey(),
            'order_id' => $existing->getKey(),
        ])->validate()->execute();
    } catch (ValidationException $e) {
        $messages = data_get($e->errors(), 'order_id');
    }

    expect($messages ?? [])->toBe([
        'The order must be a purchase order.',
        'The order is already invoiced.',
    ])
        ->and($purchaseInvoice->refresh()->order_id)->toBeNull();
});
