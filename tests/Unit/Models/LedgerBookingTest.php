<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\LedgerBooking;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use Illuminate\Support\Facades\Context;

beforeEach(function (): void {
    $this->createBooking = fn (Tenant $tenant, array $attributes = []): LedgerBooking => LedgerBooking::factory()->create([
        'tenant_id' => $tenant->getKey(),
        'debit_ledger_account_id' => LedgerAccount::factory()
            ->create(['tenant_id' => $tenant->getKey()])
            ->getKey(),
        'credit_ledger_account_id' => LedgerAccount::factory()
            ->create(['tenant_id' => $tenant->getKey()])
            ->getKey(),
        ...$attributes,
    ]);
});

test('belongs to a tenant', function (): void {
    $tenant = Tenant::factory()->create();

    expect(($this->createBooking)($tenant)->tenant()->first()?->getKey())->toBe($tenant->getKey());
});

test('follows the tenants of the user', function (): void {
    $tenant = Tenant::factory()->create();
    $booking = ($this->createBooking)($tenant);
    ($this->createBooking)(Tenant::factory()->create());

    $user = User::factory()->create();
    $user->tenants()->attach($tenant->getKey());

    $this->be($user, 'web');
    Context::flush();

    expect(LedgerBooking::query()->pluck('id')->all())->toBe([$booking->getKey()]);
});

test('the balance of an order does not depend on the tenants of the user', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $order = Order::factory()->create([
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order])
            ->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => PaymentType::factory()->create()->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'total_gross_price' => 1190,
    ]);

    ($this->createBooking)(Tenant::factory()->create(), [
        'source_type' => $order->getMorphClass(),
        'source_id' => $order->getKey(),
        'amount' => 1190,
    ]);

    $user = User::factory()->create();
    $user->tenants()->attach($this->dbTenant->getKey());

    $this->be($user, 'web');
    Context::flush();

    expect((float) $order->refresh()->calculateBalance()->balance)->toBe(0.0);
});
