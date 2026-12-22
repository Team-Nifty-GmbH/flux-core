<?php

use FluxErp\Actions\OrderPosition\CreateOrderPosition;
use FluxErp\Actions\Product\CreateProduct;
use FluxErp\Actions\Product\RestoreProduct;
use FluxErp\Actions\Product\UpdateProduct;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\Tenant;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;

beforeEach(function (): void {
    Warehouse::factory()->create(['is_default' => true]);
    $this->vatRate = VatRate::factory()->create(['is_sales' => true]);

    $this->revenueAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'number' => '8400',
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Revenue,
    ]);

    $this->createOrder = function (OrderTypeEnum $type, ?Tenant $tenant = null, array $contactData = []): Order {
        $tenant ??= $this->dbTenant;
        $contact = Contact::factory()->create($contactData);
        $address = Address::factory()->create(['contact_id' => $contact->getKey()]);

        return Order::factory()->create([
            'order_type_id' => OrderType::factory()
                ->create(['order_type_enum' => $type, 'is_active' => true])
                ->getKey(),
            'address_invoice_id' => $address->getKey(),
            'contact_id' => $contact->getKey(),
            'payment_type_id' => PaymentType::factory()
                ->hasAttached($tenant, relationship: 'tenants')
                ->create()
                ->getKey(),
            'price_list_id' => PriceList::factory()->create()->getKey(),
            'tenant_id' => $tenant->getKey(),
            'currency_id' => Currency::factory()->create()->getKey(),
            'language_id' => $this->defaultLanguage->getKey(),
            'is_locked' => false,
        ]);
    };

    $this->createPosition = fn (Order $order, Product $product, array $data = []) => CreateOrderPosition::make(
        array_merge([
            'order_id' => $order->getKey(),
            'product_id' => $product->getKey(),
            'vat_rate_id' => $this->vatRate->getKey(),
            'amount' => 1,
            'unit_price' => 10,
        ], $data)
    )
        ->validate()
        ->execute();
});

test('a product stores its revenue ledger account', function (): void {
    $product = CreateProduct::make([
        'name' => 'Consulting hour',
        'vat_rate_id' => $this->vatRate->getKey(),
        'ledger_account_id' => $this->revenueAccount->getKey(),
    ])
        ->validate()
        ->execute();

    expect($product->ledger_account_id)->toBe($this->revenueAccount->getKey())
        ->and($product->ledgerAccount->is($this->revenueAccount))->toBeTrue();
});

test('a product refuses a ledger account that is no revenue account', function (): void {
    $expenseAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);

    CreateProduct::assertValidationErrors([
        'name' => 'Consulting hour',
        'vat_rate_id' => $this->vatRate->getKey(),
        'ledger_account_id' => $expenseAccount->getKey(),
    ], 'ledger_account_id');

    UpdateProduct::assertValidationErrors([
        'id' => Product::factory()->create()->getKey(),
        'ledger_account_id' => $expenseAccount->getKey(),
    ], 'ledger_account_id');

    $trashedProduct = Product::factory()->create();
    $trashedProduct->delete();

    RestoreProduct::assertValidationErrors([
        'id' => $trashedProduct->getKey(),
        'ledger_account_id' => $expenseAccount->getKey(),
    ], 'ledger_account_id');
});

test('a product refuses a deleted ledger account', function (): void {
    $this->revenueAccount->delete();

    CreateProduct::assertValidationErrors([
        'name' => 'Consulting hour',
        'vat_rate_id' => $this->vatRate->getKey(),
        'ledger_account_id' => $this->revenueAccount->getKey(),
    ], 'ledger_account_id');
});

test('updating a product sets and clears its ledger account', function (): void {
    $product = Product::factory()->create();

    UpdateProduct::make([
        'id' => $product->getKey(),
        'ledger_account_id' => $this->revenueAccount->getKey(),
    ])
        ->validate()
        ->execute();

    expect($product->refresh()->ledger_account_id)->toBe($this->revenueAccount->getKey());

    UpdateProduct::make([
        'id' => $product->getKey(),
        'ledger_account_id' => null,
    ])
        ->validate()
        ->execute();

    expect($product->refresh()->ledger_account_id)->toBeNull();
});

test('a sales position takes the ledger account of its product', function (): void {
    $product = Product::factory()->create(['ledger_account_id' => $this->revenueAccount->getKey()]);

    $position = ($this->createPosition)(($this->createOrder)(OrderTypeEnum::Order), $product);

    expect($position->ledger_account_id)->toBe($this->revenueAccount->getKey());
});

test('an own ledger account on the position wins over the product', function (): void {
    $otherAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Revenue,
    ]);
    $product = Product::factory()->create(['ledger_account_id' => $this->revenueAccount->getKey()]);

    $position = ($this->createPosition)(
        ($this->createOrder)(OrderTypeEnum::Order),
        $product,
        ['ledger_account_id' => $otherAccount->getKey()]
    );

    expect($position->ledger_account_id)->toBe($otherAccount->getKey());
});

test('a purchase position keeps the expense account of the supplier', function (): void {
    $expenseAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
    ]);
    $product = Product::factory()->create(['ledger_account_id' => $this->revenueAccount->getKey()]);

    $position = ($this->createPosition)(
        ($this->createOrder)(OrderTypeEnum::Purchase, contactData: [
            'expense_ledger_account_id' => $expenseAccount->getKey(),
        ]),
        $product
    );

    expect($position->ledger_account_id)->toBe($expenseAccount->getKey());
});

test('a position in another tenant takes the account with the same number there', function (): void {
    $otherTenant = Tenant::factory()->create();
    $otherRevenueAccount = LedgerAccount::factory()->create([
        'tenant_id' => $otherTenant->getKey(),
        'number' => '8400',
        'ledger_account_type_enum' => LedgerAccountTypeEnum::Revenue,
    ]);
    $product = Product::factory()->create(['ledger_account_id' => $this->revenueAccount->getKey()]);

    $position = ($this->createPosition)(($this->createOrder)(OrderTypeEnum::Order, $otherTenant), $product);

    expect($position->ledger_account_id)->toBe($otherRevenueAccount->getKey());
});

test('a position in a tenant without that account number stays without ledger account', function (): void {
    $otherTenant = Tenant::factory()->create();
    $product = Product::factory()->create(['ledger_account_id' => $this->revenueAccount->getKey()]);

    $position = ($this->createPosition)(($this->createOrder)(OrderTypeEnum::Order, $otherTenant), $product);

    expect($position->ledger_account_id)->toBeNull();
});
