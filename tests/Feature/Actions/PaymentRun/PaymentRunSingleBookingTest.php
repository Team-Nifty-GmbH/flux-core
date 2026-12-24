<?php

use FluxErp\Actions\PaymentRun\CreatePaymentRun;
use FluxErp\Actions\PaymentRun\UpdatePaymentRun;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $contact = Contact::factory()->create();
    $order = Order::factory()->create([
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey(),
        'address_invoice_id' => Address::factory()->create(['contact_id' => $contact->getKey()])->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'invoice_number' => 'RE-' . fake()->unique()->numberBetween(),
        'total_gross_price' => 100,
    ]);

    $this->data = [
        'bank_connection_id' => BankConnection::factory()->create()->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => 100.00],
        ],
    ];
});

test('create payment run keeps single booking by default', function (): void {
    $run = CreatePaymentRun::make($this->data)->validate()->execute();

    expect((bool) $run->fresh()->is_single_booking)->toBeTrue();
});

test('create payment run stores is_single_booking', function (): void {
    $run = CreatePaymentRun::make(array_merge($this->data, ['is_single_booking' => false]))
        ->validate()
        ->execute();

    expect((bool) $run->fresh()->is_single_booking)->toBeFalse();
});

test('update payment run stores is_single_booking', function (): void {
    $run = CreatePaymentRun::make($this->data)->validate()->execute();

    UpdatePaymentRun::make(['id' => $run->getKey(), 'is_single_booking' => false])
        ->validate()
        ->execute();

    expect((bool) $run->fresh()->is_single_booking)->toBeFalse();
});

test('create payment run accepts a uuid', function (): void {
    $uuid = Str::uuid()->toString();

    $run = CreatePaymentRun::make(array_merge($this->data, ['uuid' => $uuid]))
        ->validate()
        ->execute();

    expect($run->fresh()->uuid)->toBe($uuid);

    CreatePaymentRun::assertValidationErrors(array_merge($this->data, ['uuid' => $uuid]), 'uuid');
});
