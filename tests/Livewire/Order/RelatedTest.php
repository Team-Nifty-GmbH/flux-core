<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\Forms\OrderForm;
use FluxErp\Livewire\Order\Related;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\FixedAsset;
use FluxErp\Models\Language;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Permission;
use FluxErp\Models\PriceList;
use Livewire\Livewire;

beforeEach(function (): void {
    $contact = Contact::factory()->create();

    $address = Address::factory()->create([
        'contact_id' => $contact->id,
    ]);

    $currency = Currency::factory()->create();

    $language = Language::factory()->create();

    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
    ]);

    $paymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create();

    $priceList = PriceList::factory()->create();

    $this->order = Order::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $language->id,
        'order_type_id' => $orderType->id,
        'payment_type_id' => $paymentType->id,
        'price_list_id' => $priceList->id,
        'currency_id' => $currency->id,
        'address_invoice_id' => $address->id,
        'address_delivery_id' => $address->id,
        'is_locked' => false,
    ]);

    Order::factory()->count(3)->create([
        'parent_id' => $this->order->id,
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $language->id,
        'order_type_id' => $orderType->id,
        'payment_type_id' => $paymentType->id,
        'price_list_id' => $priceList->id,
        'currency_id' => $currency->id,
        'address_invoice_id' => $address->id,
        'address_delivery_id' => $address->id,
        'is_locked' => false,
    ]);
});

test('renders successfully', function (): void {
    $form = new OrderForm(Livewire::new(Related::class), 'order');
    $form->fill($this->order);

    Livewire::test(Related::class, ['order' => $form])
        ->assertOk();
});

test('shows the fixed assets of the order to users who may open them', function (): void {
    $permission = Permission::findOrCreate(route_to_permission('accounting.fixed-assets.id', false), 'web');
    $form = new OrderForm(Livewire::new(Related::class), 'order');
    $form->fill($this->order);
    $related = fn () => Livewire::test(Related::class, ['order' => $form]);

    $this->user->givePermissionTo($permission);
    $related()->assertDontSee(__('Fixed Assets'));

    FixedAsset::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'ledger_account_id' => LedgerAccount::factory()
            ->create(['tenant_id' => $this->dbTenant->getKey()])
            ->getKey(),
        'depreciation_ledger_account_id' => LedgerAccount::factory()
            ->create(['tenant_id' => $this->dbTenant->getKey()])
            ->getKey(),
        'order_id' => $this->order->getKey(),
    ]);
    $related()->assertSee(__('Fixed Assets'));

    $this->user->revokePermissionTo($permission);
    $related()->assertDontSee(__('Fixed Assets'));
});
