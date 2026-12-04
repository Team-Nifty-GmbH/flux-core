<?php

use FluxErp\Actions\Order\CreateOrder;
use FluxErp\Actions\Order\DeleteOrder;
use FluxErp\Actions\Order\UpdateOrder;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Warehouse;

beforeEach(function (): void {
    Warehouse::factory()->create(['is_default' => true]);
    $this->contact = Contact::factory()->create();
    $this->address = Address::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $this->orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $this->paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create();
    $this->priceList = PriceList::factory()->create();
    $this->currency = Currency::factory()->create();
    $this->us = Country::query()->where('iso_alpha2', 'US')->first()
        ?? Country::factory()->create([
            'iso_alpha2' => 'US',
            'language_id' => $this->defaultLanguage->getKey(),
            'currency_id' => $this->currency->getKey(),
        ]);
});

test('create order', function (): void {
    $order = CreateOrder::make([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ])->validate()->execute();

    expect($order)
        ->toBeInstanceOf(Order::class)
        ->order_number->not->toBeNull()
        ->contact_id->toBe($this->contact->getKey());
});

test('create order requires contact and address', function (): void {
    CreateOrder::assertValidationErrors([
        'order_type_id' => $this->orderType->getKey(),
    ], ['contact_id', 'address_invoice_id']);
});

test('create purchase order keeps the delivery address empty', function (OrderTypeEnum $orderTypeEnum): void {
    $deliveryAddress = Address::factory()->create(['contact_id' => $this->contact->getKey()]);
    $this->contact->update(['delivery_address_id' => $deliveryAddress->getKey()]);

    $order = CreateOrder::make([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => $orderTypeEnum, 'is_active' => true])
            ->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ])->validate()->execute();

    expect($order->address_delivery_id)->toBeNull()
        ->and($order->address_delivery)->toBeNull();
})->with([
    OrderTypeEnum::Purchase,
    OrderTypeEnum::PurchaseRefund,
    OrderTypeEnum::PurchaseSubscription,
]);

test('create purchase order keeps a delivery address given explicitly', function (): void {
    $deliveryAddress = Address::factory()->create(['contact_id' => $this->contact->getKey()]);

    $order = CreateOrder::make([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'address_delivery_id' => $deliveryAddress->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Purchase, 'is_active' => true])
            ->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ])->validate()->execute();

    expect($order->address_delivery_id)->toBe($deliveryAddress->getKey());
});

test('create sales order falls back to the delivery address of the contact', function (): void {
    $deliveryAddress = Address::factory()->create(['contact_id' => $this->contact->getKey()]);
    $this->contact->update(['delivery_address_id' => $deliveryAddress->getKey()]);

    $order = CreateOrder::make([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ])->validate()->execute();

    expect($order->address_delivery_id)->toBe($deliveryAddress->getKey());
});

test('create sales order without contact delivery address falls back to the invoice address', function (): void {
    $this->contact->update(['delivery_address_id' => null]);

    $order = CreateOrder::make([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ])->validate()->execute();

    expect($order->address_delivery_id)->toBe($this->address->getKey());
});

test('update order', function (): void {
    $order = Order::factory()->create([
        'order_type_id' => $this->orderType->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'contact_id' => $this->contact->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $this->currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => false,
    ]);

    $updated = UpdateOrder::make([
        'id' => $order->getKey(),
        'header' => 'Updated header text',
    ])->validate()->execute();

    expect($updated->header)->toBe('Updated header text');
});

test('update locked order fails', function (): void {
    $order = Order::factory()->create([
        'order_type_id' => $this->orderType->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'contact_id' => $this->contact->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $this->currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => true,
    ]);

    UpdateOrder::assertValidationErrors([
        'id' => $order->getKey(),
        'header' => 'Should fail',
    ], 'is_locked');
});

test('delete order', function (): void {
    $order = Order::factory()->create([
        'order_type_id' => $this->orderType->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'contact_id' => $this->contact->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $this->currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => false,
    ]);

    $result = DeleteOrder::make(['id' => $order->getKey()])
        ->validate()->execute();

    expect($result)->toBeTrue();
});

test('delete locked order fails', function (): void {
    $order = Order::factory()->create([
        'order_type_id' => $this->orderType->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'contact_id' => $this->contact->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $this->currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => true,
    ]);

    DeleteOrder::assertValidationErrors([
        'id' => $order->getKey(),
    ], 'is_locked');
});

test('update order keeps the country in the invoice address snapshot', function (): void {
    $country = Country::factory()->create([
        'currency_id' => $this->currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ]);
    $this->address->update(['country_id' => $country->getKey()]);

    $order = CreateOrder::make([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ])->validate()->execute();

    expect($order->address_invoice)->toHaveKey('country_id', $country->getKey());

    $updated = UpdateOrder::make([
        'id' => $order->getKey(),
        'address_invoice' => $order->address_invoice,
    ])->validate()->execute();

    expect($updated->address_invoice)->toHaveKey('country_id', $country->getKey());
});

test('update order rejects a payment discount above 100 percent', function (): void {
    $order = Order::factory()->create([
        'order_type_id' => $this->orderType->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'contact_id' => $this->contact->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $this->currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => false,
    ]);

    UpdateOrder::assertValidationErrors([
        'id' => $order->getKey(),
        'payment_discount_percent' => 3,
    ], 'payment_discount_percent');
});

test('create order takes the payment type of the contact that matches the order type', function (OrderTypeEnum $orderTypeEnum, bool $usesPurchasePaymentType): void {
    $purchasePaymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create(['is_purchase' => true]);
    $this->contact->update([
        'payment_type_id' => $this->paymentType->getKey(),
        'purchase_payment_type_id' => $purchasePaymentType->getKey(),
    ]);

    $order = CreateOrder::make([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => $orderTypeEnum, 'is_active' => true])
            ->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ])->validate()->execute();

    expect($order->payment_type_id)->toBe(
        $usesPurchasePaymentType ? $purchasePaymentType->getKey() : $this->paymentType->getKey()
    );
})->with([
    [OrderTypeEnum::Purchase, true],
    [OrderTypeEnum::PurchaseRefund, true],
    [OrderTypeEnum::PurchaseSubscription, true],
    [OrderTypeEnum::Order, false],
]);

test('create purchase order falls back to the sales payment type of the contact', function (): void {
    $this->contact->update([
        'payment_type_id' => $this->paymentType->getKey(),
        'purchase_payment_type_id' => null,
    ]);

    $order = CreateOrder::make([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Purchase, 'is_active' => true])
            ->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ])->validate()->execute();

    expect($order->payment_type_id)->toBe($this->paymentType->getKey());
});

test('changing the invoice address of a purchase order takes the purchase payment type of the contact', function (): void {
    $purchasePaymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create(['is_purchase' => true]);
    $supplier = Contact::factory()->create([
        'payment_type_id' => $this->paymentType->getKey(),
        'purchase_payment_type_id' => $purchasePaymentType->getKey(),
    ]);
    $supplierAddress = Address::factory()->create([
        'contact_id' => $supplier->getKey(),
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $order = CreateOrder::make([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Purchase, 'is_active' => true])
            ->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ])->validate()->execute();

    $order->update([
        'contact_id' => $supplier->getKey(),
        'address_invoice_id' => $supplierAddress->getKey(),
    ]);

    expect($order->refresh()->payment_type_id)->toBe($purchasePaymentType->getKey());
});

test('update order stores a us bank account without iban', function (): void {
    $order = Order::factory()->create([
        'order_type_id' => $this->orderType->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'contact_id' => $this->contact->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $this->currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => false,
    ]);

    $updated = UpdateOrder::make([
        'id' => $order->getKey(),
        'account_number' => '1234-5678 9',
        'bank_code' => '026-009 593',
        'bank_country_id' => $this->us->getKey(),
        'bic' => 'CHASUS33',
    ])->validate()->execute();

    expect($updated)
        ->account_number->toBe('123456789')
        ->bank_code->toBe('026009593')
        ->bank_country_id->toBe($this->us->getKey())
        ->iban->toBeNull();
});

test('update order rejects an invalid us routing number', function (): void {
    $order = Order::factory()->create([
        'order_type_id' => $this->orderType->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'contact_id' => $this->contact->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $this->currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => false,
    ]);

    UpdateOrder::assertValidationErrors([
        'id' => $order->getKey(),
        'account_number' => '123456789',
        'bank_code' => '026009594',
        'bank_country_id' => $this->us->getKey(),
        'bic' => 'CHASUS33',
    ], 'bank_code');
});

test('create order with an account number does not take the iban of the first contact connection', function (): void {
    ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'iban' => 'AT611904300234573201',
        'account_number' => null,
        'bic' => 'BKAUATWWXXX',
    ]);

    $order = CreateOrder::make([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'account_number' => '123456789',
        'bank_code' => '021000021',
        'bank_country_id' => $this->us->getKey(),
        'bic' => 'CHASUS33',
    ])->validate()->execute()->refresh();

    expect($order)
        ->iban->toBeNull()
        ->account_number->toBe('123456789')
        ->bank_code->toBe('021000021')
        ->bic->toBe('CHASUS33')
        ->contact_bank_connection_id->toBeNull();
});

test('order account number requires bank code, country and bic', function (): void {
    CreateOrder::assertValidationErrors([
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'payment_type_id' => $this->paymentType->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'currency_id' => $this->currency->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'account_number' => '123456789',
    ], ['bank_code', 'bank_country_id', 'bic']);
});
