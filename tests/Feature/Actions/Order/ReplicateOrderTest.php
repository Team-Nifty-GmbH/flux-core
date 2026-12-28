<?php

use FluxErp\Actions\Order\ReplicateOrder;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Discount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Price;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\User;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

test('copies position discounts when creating retoure', function (): void {
    // Arrange: Create an order with a position that has a discount
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $vatRate = VatRate::default();
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();

    $product = Product::factory()->create();

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $retoureOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
    ]);

    $orderPosition = OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'discount_percentage' => 0.1,
        'is_free_text' => true,
    ]);

    // Create a discount for the order position (10% discount)
    Discount::factory()->create([
        'model_type' => morph_alias(OrderPosition::class),
        'model_id' => $orderPosition->getKey(),
        'discount' => 0.1,
        'is_percentage' => true,
    ]);

    // Act: Create a retoure from the order
    $retoure = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    // Assert: The retoure should have the position with the discount copied
    $retoure->refresh();
    $retourePosition = $retoure->orderPositions->first();

    expect($retourePosition)->not->toBeNull()
        ->and($retourePosition->discounts)->toHaveCount(1)
        ->and((float) $retourePosition->discounts->first()->discount)->toBe(0.1)
        ->and($retourePosition->discounts->first()->is_percentage)->toBeTrue();
});

test('copies order-level discounts when creating retoure', function (): void {
    // Arrange: Create an order with an order-level discount
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $vatRate = VatRate::default();
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();

    $product = Product::factory()->create();

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $retoureOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
    ]);

    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'amount' => 1,
        'total_gross_price' => 119,
        'total_net_price' => 100,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'is_free_text' => true,
    ]);

    // Create an order-level discount (like "CULT Händlerrabatt" or "Transport 100%")
    Discount::factory()->create([
        'model_type' => morph_alias(Order::class),
        'model_id' => $order->getKey(),
        'name' => 'Händlerrabatt',
        'discount' => 0.1,
        'is_percentage' => true,
    ]);

    // Act: Create a retoure from the order
    $retoure = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    // Assert: The retoure should have the order-level discount copied
    $retoure->refresh();
    $retoureDiscounts = Discount::query()
        ->where('model_type', morph_alias(Order::class))
        ->where('model_id', $retoure->getKey())
        ->get();

    expect($retoureDiscounts)->toHaveCount(1)
        ->and($retoureDiscounts->first()->name)->toBe('Händlerrabatt')
        ->and((float) $retoureDiscounts->first()->discount)->toBe(0.1)
        ->and($retoureDiscounts->first()->is_percentage)->toBeTrue();
});

test('preserves implicit discounts when position has zero total but no discount_percentage', function (): void {
    // Arrange: Create an order with a position that has 100% discount applied directly
    // This simulates positions where the discount was set via total_net_price = 0
    // without setting discount_percentage (legacy data scenario)
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $vatRate = VatRate::default();
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();
    $warehouse = Warehouse::factory()->create();

    $product = Product::factory()->create();

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $retoureOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
    ]);

    // Create position with 100% implicit discount (total = 0 but no discount_percentage)
    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'warehouse_id' => $warehouse->getKey(),
        'amount' => 10,
        'signed_amount' => 10,
        'discount_percentage' => null,
        'total_base_gross_price' => 595,
        'total_base_net_price' => 500,
        'total_gross_price' => 0,
        'total_net_price' => 0,
        'unit_net_price' => 50,
        'unit_gross_price' => 59.50,
        'is_free_text' => false,
        'is_net' => true,
    ]);

    $order->calculatePrices()->save();

    // Act: Create a retoure from the order
    $retoure = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    // Assert: The retoure position should also have total = 0 (100% discount preserved)
    $retoure->refresh();
    $retourePosition = $retoure->orderPositions->first();

    expect($retourePosition)->not->toBeNull()
        ->and((float) $retourePosition->total_net_price)->toBe(0.0)
        ->and((float) $retourePosition->total_gross_price)->toBe(0.0)
        ->and((float) $retourePosition->discount_percentage)->toBe(1.0);
});

test('retoure total equals negative of original total', function (): void {
    // A4: Simplified - just verify total sums to zero
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    // Use explicit 19% VAT rate
    $vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();
    $warehouse = Warehouse::factory()->create();
    // Ensure product uses the same vat_rate
    $product = Product::factory()->create(['vat_rate_id' => $vatRate->getKey()]);

    // Create explicit price in the price list to avoid using random prices from DB
    Price::factory()->create([
        'price_list_id' => $priceList->getKey(),
        'product_id' => $product->getKey(),
        'price' => 100,
    ]);

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $retoureOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
    ]);

    // Position with 50% implicit discount (is_free_text=false)
    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'warehouse_id' => $warehouse->getKey(),
        'amount' => 2,
        'signed_amount' => 2,
        'discount_percentage' => null,
        'total_base_gross_price' => 238,
        'total_base_net_price' => 200,
        'total_gross_price' => 119,
        'total_net_price' => 100,
        'vat_price' => 19,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'vat_rate_percentage' => 0.19,
        'is_alternative' => false,
        'is_free_text' => false,
        'is_net' => true,
    ]);

    $order->calculatePrices()->save();

    // Act
    $retoure = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    // Assert: Retoure total should be negative of original
    $retoure->refresh();
    $order->refresh();

    expect(bcadd($order->total_net_price, $retoure->total_net_price, 2))->toBe('0.00')
        ->and(bcadd($order->total_gross_price, $retoure->total_gross_price, 2))->toBe('0.00');
});

test('handles vat rate mix correctly when creating retoure', function (): void {
    // A5: Retoure von Order mit MwSt-Mix (7%/19%)
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $vatRate19 = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $vatRate7 = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();
    $warehouse = Warehouse::factory()->create();
    // Create products with matching vat_rate_id and explicit prices
    $product19 = Product::factory()->create(['vat_rate_id' => $vatRate19->getKey()]);
    $product7 = Product::factory()->create(['vat_rate_id' => $vatRate7->getKey()]);

    // Create explicit prices in the price list to avoid using random prices from DB
    Price::factory()->create([
        'price_list_id' => $priceList->getKey(),
        'product_id' => $product19->getKey(),
        'price' => 100,
    ]);
    Price::factory()->create([
        'price_list_id' => $priceList->getKey(),
        'product_id' => $product7->getKey(),
        'price' => 100,
    ]);

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $retoureOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
    ]);

    // Position with 19% VAT (is_free_text=false for proper calculation)
    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product19->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate19->getKey(),
        'warehouse_id' => $warehouse->getKey(),
        'amount' => 1,
        'signed_amount' => 1,
        'discount_percentage' => null,
        'total_base_gross_price' => 119,
        'total_base_net_price' => 100,
        'total_gross_price' => 119,
        'total_net_price' => 100,
        'vat_price' => 19,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'vat_rate_percentage' => 0.19,
        'is_alternative' => false,
        'is_free_text' => false,
        'is_net' => true,
    ]);

    // Position with 7% VAT
    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product7->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate7->getKey(),
        'warehouse_id' => $warehouse->getKey(),
        'amount' => 1,
        'signed_amount' => 1,
        'discount_percentage' => null,
        'total_base_gross_price' => 107,
        'total_base_net_price' => 100,
        'total_gross_price' => 107,
        'total_net_price' => 100,
        'vat_price' => 7,
        'unit_net_price' => 100,
        'unit_gross_price' => 107,
        'vat_rate_percentage' => 0.07,
        'is_alternative' => false,
        'is_free_text' => false,
        'is_net' => true,
    ]);

    $order->calculatePrices()->save();

    // Act
    $retoure = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    // Assert
    $retoure->refresh();
    $order->refresh();

    // Net prices should sum to zero
    expect(bcadd($order->total_net_price, $retoure->total_net_price, 2))->toBe('0.00');

    // Gross prices should sum to zero
    expect(bcadd($order->total_gross_price, $retoure->total_gross_price, 2))->toBe('0.00');

    // VAT rates should be preserved
    $retourePositions = $retoure->orderPositions;
    expect($retourePositions)->toHaveCount(2);
});

test('preserves discounts when creating split order', function (): void {
    // B3: Teilauftrag mit Rabatten
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();
    $warehouse = Warehouse::factory()->create();
    $product = Product::factory()->create(['vat_rate_id' => $vatRate->getKey()]);

    Price::factory()->create([
        'price_list_id' => $priceList->getKey(),
        'product_id' => $product->getKey(),
        'price' => 100,
    ]);

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $splitOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::SplitOrder,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => null,
        'is_locked' => true,
    ]);

    // Position with 20% discount
    $orderPosition = OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'warehouse_id' => $warehouse->getKey(),
        'amount' => 10,
        'signed_amount' => 10,
        'discount_percentage' => 0.2,
        'total_base_gross_price' => 1190,
        'total_base_net_price' => 1000,
        'total_gross_price' => 952,
        'total_net_price' => 800,  // 1000 * 0.8 = 800 (20% discount)
        'vat_price' => 152,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'vat_rate_percentage' => 0.19,
        'is_alternative' => false,
        'is_free_text' => false,
        'is_net' => true,
    ]);

    $order->calculatePrices()->save();

    // Act: Create split order with half the amount
    $splitOrder = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $splitOrderType->getKey(),
        'order_positions' => [
            ['id' => $orderPosition->getKey(), 'amount' => 5],
        ],
    ])
        ->validate()
        ->execute();

    // Assert
    $splitOrder->refresh();
    $splitPosition = $splitOrder->orderPositions->first();

    // Discount should be preserved
    expect((float) $splitPosition->discount_percentage)->toBe(0.2)
        // Total should be half of original (with discount applied)
        ->and(bccomp($splitPosition->total_net_price, '400', 2))->toBe(0); // 500 * 0.8 = 400
});

test('calculates order with 100 percent position discount correctly', function (): void {
    // C1: Order mit 100% Positions-Rabatt
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $vatRate = VatRate::default();
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();

    $product = Product::factory()->create();

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_locked' => false,
    ]);

    // Position with 100% discount (free item)
    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'amount' => 1,
        'discount_percentage' => 1.0,
        'total_base_gross_price' => 119,
        'total_base_net_price' => 100,
        'total_gross_price' => 0,
        'total_net_price' => 0,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'is_alternative' => false,
        'is_free_text' => true,
        'is_net' => true,
    ]);

    $order->calculatePrices()->save();

    // Assert
    $order->refresh();
    expect((float) $order->total_net_price)->toBe(0.0)
        ->and((float) $order->total_gross_price)->toBe(0.0);
});

test('returned split order makes amount available again for original', function (): void {
    // Scenario: Original (10) → Split Order (5) → Retoure of Split (5) = 10 available again
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();
    $warehouse = Warehouse::factory()->create();
    $product = Product::factory()->create(['vat_rate_id' => $vatRate->getKey()]);

    Price::factory()->create([
        'price_list_id' => $priceList->getKey(),
        'product_id' => $product->getKey(),
        'price' => 100,
    ]);

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $splitOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::SplitOrder,
        'is_active' => true,
    ]);

    $retoureOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    // Step 1: Create original order with 10 items
    $originalOrder = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => null,
        'is_locked' => true,
    ]);

    $originalPosition = OrderPosition::factory()->create([
        'order_id' => $originalOrder->getKey(),
        'product_id' => $product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'warehouse_id' => $warehouse->getKey(),
        'amount' => 10,
        'signed_amount' => 10,
        'discount_percentage' => 0, // Explicit no discount
        'total_base_gross_price' => 1190,
        'total_base_net_price' => 1000,
        'total_gross_price' => 1190,
        'total_net_price' => 1000,
        'vat_price' => 190,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'vat_rate_percentage' => 0.19,
        'is_alternative' => false,
        'is_free_text' => false,
        'is_net' => true,
    ]);

    $originalOrder->calculatePrices()->save();

    // Step 2: Create split order with 5 items
    $splitOrder = ReplicateOrder::make([
        'id' => $originalOrder->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $splitOrderType->getKey(),
        'order_positions' => [
            ['id' => $originalPosition->getKey(), 'amount' => 5],
        ],
    ])
        ->validate()
        ->execute();

    $splitOrder->refresh();
    $splitOrder
        ->getSerialNumber('invoice_number')
        ->save();
    $splitPosition = $splitOrder->orderPositions->first();

    // Verify split order has correct origin_position_id and amounts
    expect($splitPosition->origin_position_id)->toBe($originalPosition->getKey())
        ->and((float) $splitPosition->amount)->toBe(5.0)
        ->and((float) $splitPosition->signed_amount)->toBe(5.0);

    // Step 3: Create retoure of the split order (return all 5 items)
    $retoure = ReplicateOrder::make([
        'id' => $splitOrder->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    $retoure->refresh();
    $retourePosition = $retoure->orderPositions->first();

    // Verify retoure has correct origin_position_id (points to split order position)
    expect($retourePosition->origin_position_id)->toBe($splitPosition->getKey())
        ->and((float) $retourePosition->amount)->toBe(5.0)
        ->and((float) $retourePosition->signed_amount)->toBe(-5.0); // Negative for retoure

    // Step 4: Calculate available amount from original order
    // The split order was fully returned, so original should have 10 available again
    $signedAmounts = DB::select(
        'WITH RECURSIVE siblings AS (
            SELECT id, origin_position_id, signed_amount
            FROM order_positions
            WHERE order_id = ' . $originalOrder->getKey() . '
            UNION ALL
            SELECT op.id, op.origin_position_id, op.signed_amount
            FROM order_positions op
            INNER JOIN siblings s ON s.id = op.origin_position_id
            WHERE op.deleted_at IS NULL
        )
        SELECT * FROM siblings'
    );

    $allPositions = array_map(fn ($item) => (array) $item, $signedAmounts);

    // Calculate using the same logic as ReplicateOrderPositionList
    $rootId = $originalPosition->getKey();
    $root = array_find($allPositions, fn ($p) => $p['id'] === $rootId);
    $rootAmount = bcabs($root['signed_amount']);

    $directChildren = array_filter(
        $allPositions,
        fn ($p) => $p['origin_position_id'] === $rootId
    );

    $consumed = '0';
    foreach ($directChildren as $child) {
        if (bccomp($child['signed_amount'], 0) === -1) {
            $consumed = bcadd($consumed, bcabs($child['signed_amount']));
        } else {
            $childAmount = bcabs($child['signed_amount']);
            // Find retoures of this child
            $childRetoures = array_filter(
                $allPositions,
                fn ($p) => $p['origin_position_id'] === $child['id']
                    && bccomp($p['signed_amount'], 0) === -1
            );
            $returnedAmount = '0';
            foreach ($childRetoures as $retourePos) {
                $returnedAmount = bcadd($returnedAmount, bcabs($retourePos['signed_amount']));
            }
            $netConsumed = bcsub($childAmount, $returnedAmount);
            if (bccomp($netConsumed, 0) === 1) {
                $consumed = bcadd($consumed, $netConsumed);
            }
        }
    }

    $available = bcsub($rootAmount, $consumed);

    // Assert: All 10 items should be available again (split order was fully returned)
    expect(bccomp($available, '10', 0))->toBe(0);
});

test('partially returned split order reduces available amount proportionally', function (): void {
    // Scenario: Original (10) → Split Order (5) → Partial Retoure (3) = 8 available
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();
    $warehouse = Warehouse::factory()->create();
    $product = Product::factory()->create(['vat_rate_id' => $vatRate->getKey()]);

    Price::factory()->create([
        'price_list_id' => $priceList->getKey(),
        'product_id' => $product->getKey(),
        'price' => 100,
    ]);

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $splitOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::SplitOrder,
        'is_active' => true,
    ]);

    $retoureOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    // Step 1: Create original order with 10 items
    $originalOrder = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => null,
        'is_locked' => true,
    ]);

    $originalPosition = OrderPosition::factory()->create([
        'order_id' => $originalOrder->getKey(),
        'product_id' => $product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'warehouse_id' => $warehouse->getKey(),
        'amount' => 10,
        'signed_amount' => 10,
        'discount_percentage' => 0, // Explicit no discount
        'total_base_gross_price' => 1190,
        'total_base_net_price' => 1000,
        'total_gross_price' => 1190,
        'total_net_price' => 1000,
        'vat_price' => 190,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'vat_rate_percentage' => 0.19,
        'is_alternative' => false,
        'is_free_text' => false,
        'is_net' => true,
    ]);

    $originalOrder->calculatePrices()->save();

    // Step 2: Create split order with 5 items
    $splitOrder = ReplicateOrder::make([
        'id' => $originalOrder->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $splitOrderType->getKey(),
        'order_positions' => [
            ['id' => $originalPosition->getKey(), 'amount' => 5],
        ],
    ])
        ->validate()
        ->execute();

    $splitOrder->refresh();
    $splitOrder
        ->getSerialNumber('invoice_number')
        ->save();
    $splitPosition = $splitOrder->orderPositions->first();

    // Step 3: Create partial retoure of the split order (return only 3 items)
    $retoure = ReplicateOrder::make([
        'id' => $splitOrder->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
        'order_positions' => [
            ['id' => $splitPosition->getKey(), 'amount' => 3],
        ],
    ])
        ->validate()
        ->execute();

    $retoure->refresh();
    $retourePosition = $retoure->orderPositions->first();

    // Verify retoure amount
    expect((float) $retourePosition->amount)->toBe(3.0)
        ->and((float) $retourePosition->signed_amount)->toBe(-3.0);

    // Step 4: Calculate available amount from original order
    $signedAmounts = DB::select(
        'WITH RECURSIVE siblings AS (
            SELECT id, origin_position_id, signed_amount
            FROM order_positions
            WHERE order_id = ' . $originalOrder->getKey() . '
            UNION ALL
            SELECT op.id, op.origin_position_id, op.signed_amount
            FROM order_positions op
            INNER JOIN siblings s ON s.id = op.origin_position_id
            WHERE op.deleted_at IS NULL
        )
        SELECT * FROM siblings'
    );

    $allPositions = array_map(fn ($item) => (array) $item, $signedAmounts);

    $rootId = $originalPosition->getKey();
    $root = array_find($allPositions, fn ($p) => $p['id'] === $rootId);
    $rootAmount = bcabs($root['signed_amount']);

    $directChildren = array_filter(
        $allPositions,
        fn ($p) => $p['origin_position_id'] === $rootId
    );

    $consumed = '0';
    foreach ($directChildren as $child) {
        if (bccomp($child['signed_amount'], 0) === -1) {
            $consumed = bcadd($consumed, bcabs($child['signed_amount']));
        } else {
            $childAmount = bcabs($child['signed_amount']);
            $childRetoures = array_filter(
                $allPositions,
                fn ($p) => $p['origin_position_id'] === $child['id']
                    && bccomp($p['signed_amount'], 0) === -1
            );
            $returnedAmount = '0';
            foreach ($childRetoures as $retourePos) {
                $returnedAmount = bcadd($returnedAmount, bcabs($retourePos['signed_amount']));
            }
            $netConsumed = bcsub($childAmount, $returnedAmount);
            if (bccomp($netConsumed, 0) === 1) {
                $consumed = bcadd($consumed, $netConsumed);
            }
        }
    }

    $available = bcsub($rootAmount, $consumed);

    // Assert: 8 items should be available (10 - 5 + 3 = 8)
    // Original had 10, split took 5, retoure returned 3 → net consumed = 2
    expect(bccomp($available, '8', 0))->toBe(0);
});

test('direct retoure still reduces available amount to zero', function (): void {
    // Scenario: Original (10) → Direct Retoure (10) = 0 available
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();
    $warehouse = Warehouse::factory()->create();
    $product = Product::factory()->create(['vat_rate_id' => $vatRate->getKey()]);

    Price::factory()->create([
        'price_list_id' => $priceList->getKey(),
        'product_id' => $product->getKey(),
        'price' => 100,
    ]);

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $retoureOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    // Step 1: Create original order with 10 items
    $originalOrder = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
    ]);

    $originalPosition = OrderPosition::factory()->create([
        'order_id' => $originalOrder->getKey(),
        'product_id' => $product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'warehouse_id' => $warehouse->getKey(),
        'amount' => 10,
        'signed_amount' => 10,
        'discount_percentage' => 0, // Explicit no discount
        'total_base_gross_price' => 1190,
        'total_base_net_price' => 1000,
        'total_gross_price' => 1190,
        'total_net_price' => 1000,
        'vat_price' => 190,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'vat_rate_percentage' => 0.19,
        'is_alternative' => false,
        'is_free_text' => false,
        'is_net' => true,
    ]);

    $originalOrder->calculatePrices()->save();

    // Step 2: Create direct retoure of the original order (return all 10 items)
    $retoure = ReplicateOrder::make([
        'id' => $originalOrder->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    $retoure->refresh();
    $retourePosition = $retoure->orderPositions->first();

    // Verify retoure has negative signed_amount and points to original
    expect($retourePosition->origin_position_id)->toBe($originalPosition->getKey())
        ->and((float) $retourePosition->signed_amount)->toBe(-10.0);

    // Step 3: Calculate available amount from original order
    $signedAmounts = DB::select(
        'WITH RECURSIVE siblings AS (
            SELECT id, origin_position_id, signed_amount
            FROM order_positions
            WHERE order_id = ' . $originalOrder->getKey() . '
            UNION ALL
            SELECT op.id, op.origin_position_id, op.signed_amount
            FROM order_positions op
            INNER JOIN siblings s ON s.id = op.origin_position_id
            WHERE op.deleted_at IS NULL
        )
        SELECT * FROM siblings'
    );

    $allPositions = array_map(fn ($item) => (array) $item, $signedAmounts);

    $rootId = $originalPosition->getKey();
    $root = array_find($allPositions, fn ($p) => $p['id'] === $rootId);
    $rootAmount = bcabs($root['signed_amount']);

    $directChildren = array_filter(
        $allPositions,
        fn ($p) => $p['origin_position_id'] === $rootId
    );

    $consumed = '0';
    foreach ($directChildren as $child) {
        if (bccomp($child['signed_amount'], 0) === -1) {
            // Direct retoure: consumes full amount
            $consumed = bcadd($consumed, bcabs($child['signed_amount']));
        } else {
            $childAmount = bcabs($child['signed_amount']);
            $childRetoures = array_filter(
                $allPositions,
                fn ($p) => $p['origin_position_id'] === $child['id']
                    && bccomp($p['signed_amount'], 0) === -1
            );
            $returnedAmount = '0';
            foreach ($childRetoures as $retourePos) {
                $returnedAmount = bcadd($returnedAmount, bcabs($retourePos['signed_amount']));
            }
            $netConsumed = bcsub($childAmount, $returnedAmount);
            if (bccomp($netConsumed, 0) === 1) {
                $consumed = bcadd($consumed, $netConsumed);
            }
        }
    }

    $available = bcsub($rootAmount, $consumed);

    // Assert: 0 items should be available (direct retoure consumed all)
    expect(bccomp($available, '0', 0))->toBe(0);
});

test('calculates order lock recalculation correctly', function (): void {
    // C3: Order Lock → Recalculation
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();

    $product = Product::factory()->create();

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'total_net_price' => 0,
        'total_gross_price' => 0,
        'is_locked' => false,
    ]);

    // Position without calculated totals
    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'product_id' => $product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'amount' => 2,
        'discount_percentage' => null,
        'total_base_gross_price' => 238,
        'total_base_net_price' => 200,
        'total_gross_price' => 238,
        'total_net_price' => 200,
        'vat_price' => 38,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'vat_rate_percentage' => 0.19,
        'is_alternative' => false,
        'is_free_text' => true,
        'is_net' => true,
    ]);

    // Act: Calculate prices (like what happens on lock)
    $order->calculatePrices()->save();

    // Assert: Order totals should match position totals
    $order->refresh();
    expect(bccomp($order->total_net_price, '200', 2))->toBe(0)
        ->and(bccomp($order->total_gross_price, '238', 2))->toBe(0);
});

test('hangs a refund under the order it was created from', function (): void {
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $priceList = PriceList::default();
    $paymentType = PaymentType::default();
    $currency = Currency::default();

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $refundOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Refund,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
    ]);

    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => VatRate::default()->getKey(),
        'amount' => 1,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'is_free_text' => true,
    ]);

    $refund = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $refundOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    expect($refund->parent_id)->toBe($order->getKey())
        ->and($refund->created_from_id)->toBe($order->getKey());
});

test('replicate order preserves free text block parent-child structure', function (): void {
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderType->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_locked' => false,
    ]);

    $block = OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => VatRate::default()->getKey(),
        'is_free_text' => true,
        'name' => 'Block Header',
        'amount' => null,
    ]);

    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => VatRate::default()->getKey(),
        'parent_id' => $block->getKey(),
        'is_free_text' => false,
        'name' => 'Child Position 1',
        'amount' => 2,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
    ]);

    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => VatRate::default()->getKey(),
        'parent_id' => $block->getKey(),
        'is_free_text' => false,
        'name' => 'Child Position 2',
        'amount' => 1,
        'unit_net_price' => 50,
        'unit_gross_price' => 59.5,
    ]);

    $replicated = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $orderType->getKey(),
    ])
        ->validate()
        ->execute();

    $newPositions = $replicated->orderPositions()
        ->orderBy('slug_position')
        ->get();

    expect($newPositions)->toHaveCount(3);

    $newBlock = $newPositions->firstWhere('is_free_text', true);
    expect($newBlock)->not->toBeNull()
        ->and($newBlock->name)->toBe('Block Header')
        ->and($newBlock->parent_id)->toBeNull();

    $newChildren = $newPositions->where('parent_id', $newBlock->getKey());
    expect($newChildren)->toHaveCount(2)
        ->and($newChildren->pluck('name')->sort()->values()->all())
        ->toBe(['Child Position 1', 'Child Position 2']);
});

test('replicates with null agent_id when contact agent was deleted', function (OrderTypeEnum $targetEnum): void {
    $deletedAgent = User::factory()->create([
        'language_id' => $this->defaultLanguage->getKey(),
    ]);

    $contact = Contact::factory()->create([
        'has_delivery_lock' => false,
        'credit_line' => null,
        'agent_id' => $deletedAgent->getKey(),
    ]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $targetOrderType = OrderType::factory()->create([
        'order_type_enum' => $targetEnum,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'agent_id' => $deletedAgent->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => $targetEnum === OrderTypeEnum::Retoure ? Str::random() : null,
        'is_locked' => true,
    ]);

    $deletedAgent->delete();

    $replicated = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $targetOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    expect($replicated->agent_id)->toBeNull();
})->with([
    'retoure' => OrderTypeEnum::Retoure,
    'split order' => OrderTypeEnum::SplitOrder,
]);

test('replicates an order whose address snapshot points at a deleted address', function (): void {
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $deletedAddress = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $snapshot = ['id' => $deletedAddress->getKey(), 'company' => $deletedAddress->company];
    $deletedAddress->delete();

    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'address_delivery_id' => $address->getKey(),
        'address_delivery' => $snapshot,
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderType->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    $replicated = ReplicateOrder::make($order)
        ->validate()
        ->execute();

    expect($replicated->exists)->toBeTrue()
        ->and($replicated->getKey())->not->toBe($order->getKey());
});

test('replicating into a purchase order with a cleared delivery address keeps it empty', function (): void {
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);
    $deliveryAddress = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $contact->update(['delivery_address_id' => $deliveryAddress->getKey()]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'address_delivery_id' => $deliveryAddress->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    $replicated = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'address_delivery_id' => null,
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Purchase, 'is_active' => true])
            ->getKey(),
    ])
        ->validate()
        ->execute();

    expect($replicated->address_delivery_id)->toBeNull();
});

test('creates a refund from an order which itself has a parent', function (): void {
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $refundOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Refund,
        'is_active' => true,
    ]);

    $orderAttributes = [
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ];

    $newOrder = Order::factory()->create($orderAttributes);

    $order = Order::factory()->create($orderAttributes + [
        'parent_id' => $newOrder->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
    ]);

    $refund = ReplicateOrder::make([
        'id' => $order->getKey(),
        'parent_id' => $order->parent_id,
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $refundOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    expect($refund->order_type_id)->toBe($refundOrderType->getKey())
        ->and($refund->parent_id)->toBe($order->getKey());
});

test('still refuses a retoure from an order without an invoice number', function (): void {
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => null,
    ]);

    $retoureOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    expect(fn () => ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
    ])->validate())
        ->toThrow(ValidationException::class);
});

test('still refuses a split order from an order which is already invoiced', function (): void {
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
    ]);

    $splitOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::SplitOrder,
        'is_active' => true,
    ]);

    expect(fn () => ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $splitOrderType->getKey(),
    ])->validate())
        ->toThrow(ValidationException::class);
});

test('still refuses a retoure from a retoure', function (): void {
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $retoureOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    $retoure = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
    ]);

    expect(fn () => ReplicateOrder::make([
        'id' => $retoure->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $retoureOrderType->getKey(),
    ])->validate())
        ->toThrow(ValidationException::class);
});

test('refuses a refund from an order without an invoice number', function (): void {
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => null,
    ]);

    $refundOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Refund,
        'is_active' => true,
    ]);

    expect(fn () => ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $refundOrderType->getKey(),
    ])->validate())
        ->toThrow(ValidationException::class);
});

test('rebuilds the slug positions once instead of once per position', function (): void {
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);
    $currency = Currency::factory()->create();
    $priceList = PriceList::factory()->create();
    $vatRate = VatRate::factory()->create();
    $paymentType = PaymentType::factory()->hasAttached(factory: $this->dbTenant, relationship: 'tenants')->create();
    $product = Product::factory()->create();

    $orderOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
    ]);

    $warehouse = Warehouse::factory()->create();

    OrderPosition::factory()->count(6)->create([
        'order_id' => $order->getKey(),
        'product_id' => $product->getKey(),
        'warehouse_id' => $warehouse->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'amount' => 1,
    ]);

    $rebuilds = 0;
    DB::listen(function ($query) use (&$rebuilds): void {
        if (str_contains($query->sql, 'position_hierarchy')) {
            $rebuilds++;
        }
    });

    $copy = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $orderOrderType->getKey(),
    ])
        ->validate()
        ->execute();

    expect($rebuilds)->toBe(1)
        ->and($copy->orderPositions()->count())->toBe(6)
        ->and($copy->orderPositions()->pluck('slug_position')->filter()->count())->toBe(6);
});

test('applies the vat rate fitting the replicated document after the contact became tax exempt', function (
    OrderTypeEnum $sourceEnum,
    OrderTypeEnum $targetEnum,
    bool $positionHasOwnRate,
    bool $keepsInvoiceRate,
    bool $isFinalInvoice = false,
    bool $passesVatRate = false
): void {
    $reducedRate = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $exemptRate = VatRate::factory()->create(['rate_percentage' => 0, 'is_tax_exemption' => true]);

    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $sourceOrderType = OrderType::factory()->create(['order_type_enum' => $sourceEnum, 'is_active' => true]);
    $targetOrderType = OrderType::factory()->create(['order_type_enum' => $targetEnum, 'is_active' => true]);
    $isInvoiced = $isFinalInvoice || in_array($targetEnum, [OrderTypeEnum::Refund, OrderTypeEnum::Retoure]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $sourceOrderType->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => $isInvoiced ? Str::random() : null,
        'is_locked' => $isInvoiced,
        'vat_rate_id' => null,
    ]);

    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'product_id' => $positionHasOwnRate
            ? null
            : Product::factory()->create(['vat_rate_id' => $reducedRate->getKey()])->getKey(),
        'warehouse_id' => Warehouse::factory()->create()->getKey(),
        'vat_rate_id' => $positionHasOwnRate ? $reducedRate->getKey() : null,
        'vat_rate_percentage' => 0.07,
        'discount_percentage' => null,
        'amount' => 1,
        'signed_amount' => 1,
        'unit_net_price' => 180,
        'unit_gross_price' => 192.6,
        'total_net_price' => 180,
        'total_gross_price' => 192.6,
        'is_net' => true,
        'is_free_text' => false,
    ]);

    $contact->update(['vat_rate_id' => $exemptRate->getKey()]);

    $copy = ReplicateOrder::make([
        'id' => $order->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => $targetOrderType->getKey(),
        'set_new_as_parent' => $isFinalInvoice,
        ...($passesVatRate ? ['vat_rate_id' => $exemptRate->getKey()] : []),
    ])
        ->validate()
        ->execute();

    $position = $copy->orderPositions()->first();
    $multiplier = $targetEnum->multiplier();

    expect($copy->vat_rate_id)->toBe($keepsInvoiceRate ? null : $exemptRate->getKey())
        ->and($position->vat_rate_id)->toBe($keepsInvoiceRate ? $reducedRate->getKey() : $exemptRate->getKey())
        ->and((float) $position->vat_rate_percentage)->toEqual($keepsInvoiceRate ? 0.07 : 0.0)
        ->and((float) $position->total_net_price)->toEqual(180.0 * $multiplier)
        ->and((float) $position->total_gross_price)->toEqual(($keepsInvoiceRate ? 192.6 : 180.0) * $multiplier)
        ->and((float) $position->vat_price)->toEqual(($keepsInvoiceRate ? 12.6 : 0.0) * $multiplier);
})->with([
    'refund, own rate' => [OrderTypeEnum::Order, OrderTypeEnum::Refund, true, true],
    'refund, product rate' => [OrderTypeEnum::Order, OrderTypeEnum::Refund, false, true],
    'retoure, own rate' => [OrderTypeEnum::Order, OrderTypeEnum::Retoure, true, true],
    'retoure, product rate' => [OrderTypeEnum::Order, OrderTypeEnum::Retoure, false, true],
    'split order, own rate' => [OrderTypeEnum::Order, OrderTypeEnum::SplitOrder, true, true],
    'split order, product rate' => [OrderTypeEnum::Order, OrderTypeEnum::SplitOrder, false, true],
    'split order, given rate' => [OrderTypeEnum::Order, OrderTypeEnum::SplitOrder, true, false, false, true],
    'final invoice, own rate' => [OrderTypeEnum::Order, OrderTypeEnum::Order, true, true, true],
    'final invoice, product rate' => [OrderTypeEnum::Order, OrderTypeEnum::Order, false, true, true],
    'final invoice, given rate' => [OrderTypeEnum::Order, OrderTypeEnum::Order, true, false, true, true],
    'subscription invoice, own rate' => [OrderTypeEnum::Subscription, OrderTypeEnum::Order, true, false],
    'subscription invoice, product rate' => [OrderTypeEnum::Subscription, OrderTypeEnum::Order, false, false],
    'copy, own rate' => [OrderTypeEnum::Order, OrderTypeEnum::Order, true, false],
    'copy, product rate' => [OrderTypeEnum::Order, OrderTypeEnum::Order, false, false],
]);

test('a refund for another contact takes the vat rate of that contact', function (): void {
    $reducedRate = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $exemptRate = VatRate::factory()->create(['rate_percentage' => 0, 'is_tax_exemption' => true]);

    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $otherContact = Contact::factory()->create([
        'has_delivery_lock' => false,
        'credit_line' => null,
        'vat_rate_id' => $exemptRate->getKey(),
    ]);
    $otherAddress = Address::factory()->create([
        'contact_id' => $otherContact->getKey(),
        'is_main_address' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
        'vat_rate_id' => null,
    ]);

    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $reducedRate->getKey(),
        'vat_rate_percentage' => 0.07,
        'discount_percentage' => null,
        'amount' => 1,
        'signed_amount' => 1,
        'unit_net_price' => 180,
        'unit_gross_price' => 192.6,
        'total_net_price' => 180,
        'total_gross_price' => 192.6,
        'is_net' => true,
        'is_free_text' => false,
    ]);

    $refund = ReplicateOrder::make([
        'id' => $order->getKey(),
        'contact_id' => $otherContact->getKey(),
        'address_invoice_id' => $otherAddress->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Refund, 'is_active' => true])
            ->getKey(),
    ])
        ->validate()
        ->execute();

    $position = $refund->orderPositions()->first();

    expect($refund->vat_rate_id)->toBe($exemptRate->getKey())
        ->and($position->vat_rate_id)->toBe($exemptRate->getKey())
        ->and((float) $position->vat_rate_percentage)->toEqual(0.0)
        ->and((float) $position->total_gross_price)->toEqual(-180.0);
});

test('a refund keeps the invoice vat rate when the contact id is passed as string', function (): void {
    $reducedRate = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $exemptRate = VatRate::factory()->create(['rate_percentage' => 0, 'is_tax_exemption' => true]);

    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_number' => Str::random(),
        'is_locked' => true,
        'vat_rate_id' => null,
    ]);

    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $reducedRate->getKey(),
        'vat_rate_percentage' => 0.07,
        'discount_percentage' => null,
        'amount' => 1,
        'signed_amount' => 1,
        'unit_net_price' => 180,
        'unit_gross_price' => 192.6,
        'total_net_price' => 180,
        'total_gross_price' => 192.6,
        'is_net' => true,
        'is_free_text' => false,
    ]);

    $contact->update(['vat_rate_id' => $exemptRate->getKey()]);

    $refund = ReplicateOrder::make([
        'id' => $order->getKey(),
        'contact_id' => (string) $contact->getKey(),
        'address_invoice_id' => $address->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Refund, 'is_active' => true])
            ->getKey(),
    ])
        ->validate()
        ->execute();

    expect($refund->vat_rate_id)->toBeNull()
        ->and((float) $refund->orderPositions()->first()->total_gross_price)->toEqual(-192.6);
});
