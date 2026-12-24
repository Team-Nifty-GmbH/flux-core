<?php

use FluxErp\Actions\Order\UpdateLockedOrder;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\Order\OrderList;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentReminder;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\States\Order\PaymentState\Open;
use FluxErp\States\Order\PaymentState\Paid;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use function Livewire\invade;

test('renders successfully', function (): void {
    Livewire::test(OrderList::class)
        ->assertOk();
});

test('marking orders as paid dispatches one job per open order', function (): void {
    Queue::fake();

    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $orderData = [
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ];

    $open = Order::factory()->create($orderData + ['payment_state' => Open::class]);
    $alreadyPaid = Order::factory()->create($orderData + ['payment_state' => Paid::class]);

    Livewire::test(OrderList::class)
        ->set('selected', [$open->getKey(), $alreadyPaid->getKey()])
        ->call('markAsPaid')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('selected', []);

    // the order that is settled already is filtered out
    Queue::assertPushed(
        UpdateLockedOrder::class,
        fn (UpdateLockedOrder $job): bool => $job->getData('id') === $open->getKey()
            && $job->getData('payment_state') === Paid::class
    );
    Queue::assertPushed(UpdateLockedOrder::class, 1);
});

test('the dispatched job settles the order', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);

    $order = Order::factory()->create([
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'payment_state' => Open::class,
        'is_locked' => true,
    ]);

    UpdateLockedOrder::make([
        'id' => $order->getKey(),
        'payment_state' => Paid::class,
    ])
        ->validate()
        ->execute();

    expect($order->refresh()->payment_state)->toBeInstanceOf(Paid::class);
});

test('marking orders as paid does nothing without a selection', function (): void {
    Queue::fake();

    Livewire::test(OrderList::class)
        ->set('selected', [])
        ->call('markAsPaid')
        ->assertOk()
        ->assertHasNoErrors();

    Queue::assertNothingPushed();
});

function orderWithoutCoordinates(): Order
{
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);

    return Order::factory()->create([
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached(test()->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => test()->defaultLanguage->getKey(),
        'tenant_id' => test()->dbTenant->getKey(),
    ]);
}

test('does not count orders without coordinates while the map is closed', function (): void {
    orderWithoutCoordinates();

    $coordinateQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$coordinateQueries): void {
        if (str_contains($query->sql, 'latitude')) {
            $coordinateQueries++;
        }
    });

    Livewire::test(OrderList::class)
        ->assertSet('showMap', false)
        ->assertOk()
        ->assertDontSee('orders without coordinates');

    expect(0)->toBe($coordinateQueries);
});

test('counts orders without coordinates once the map is open', function (): void {
    orderWithoutCoordinates();

    Livewire::test(OrderList::class)
        ->set('showMap', true)
        ->assertOk()
        ->assertSee(__(':count orders without coordinates', ['count' => 1]));
});

test('creating payment reminders from the order list switches the modal to reminder layouts', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);

    $order = Order::factory()->create([
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_locked' => true,
        'invoice_number' => 'INV-2026-900',
        'payment_reminder_current_level' => 0,
    ]);

    $component = Livewire::test(OrderList::class)
        ->set('selected', [$order->getKey()])
        ->call('openCreatePaymentRemindersModal')
        ->assertOk()
        ->assertSet('createsPaymentReminders', true);

    expect($component->get('printLayouts'))->not->toBeEmpty();

    // Opening the regular document modal switches back to the order layouts.
    $component->call('openCreateDocumentsModal')
        ->assertSet('createsPaymentReminders', false);
});

test('creating payment reminders skips orders without a mailable address', function (): void {
    $withEmail = Contact::factory()->create();
    $addressWithEmail = Address::factory()->create([
        'contact_id' => $withEmail->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);

    $withoutEmail = Contact::factory()->create();
    $addressWithoutEmail = Address::factory()->create([
        'contact_id' => $withoutEmail->getKey(),
        'email_primary' => null,
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);

    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create();

    $makeOrder = fn (Contact $contact, Address $address, string $invoiceNumber) => Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_locked' => true,
        'invoice_number' => $invoiceNumber,
        'payment_reminder_current_level' => 0,
    ]);

    $mailable = $makeOrder($withEmail, $addressWithEmail, 'INV-2026-901');
    $unmailable = $makeOrder($withoutEmail, $addressWithoutEmail, 'INV-2026-902');

    Livewire::test(OrderList::class)
        ->set('selected', [$mailable->getKey(), $unmailable->getKey()])
        ->call('openCreatePaymentRemindersModal')
        ->call('createDocuments')
        ->assertOk();

    expect(PaymentReminder::query()->where('order_id', $mailable->getKey())->exists())->toBeTrue()
        ->and(PaymentReminder::query()->where('order_id', $unmailable->getKey())->exists())->toBeFalse();
});

test('payment reminder mails from the order list are linked to the order', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);

    $order = Order::factory()->create([
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_locked' => true,
        'invoice_number' => 'INV-2026-903',
        'payment_reminder_current_level' => 0,
    ]);

    Order::query()->whereKey($order->getKey())->update(['balance' => 100]);

    Livewire::test(OrderList::class)
        ->set('selected', [$order->getKey()])
        ->call('openCreatePaymentRemindersModal')
        ->set('selectedPrintLayouts.email', ['payment-reminder'])
        ->call('createDocuments')
        ->assertDispatched('createFromSession', function (string $event, array $params) use ($order): bool {
            $messages = session()->get($params['key']);

            return count($messages) === 1
                && $messages[0]['communicatables'] === [
                    [
                        'communicatable_type' => morph_alias(Order::class),
                        'communicatable_id' => $order->getKey(),
                    ],
                ];
        });
});

/**
 * A project that has to narrow the contact picker of the new order modal, to the
 * customers of one order type for instance, had to copy this whole view to do it. A
 * copy of a view drifts silently: it keeps rendering while the original grows fields
 * it no longer shows. The block is a section so it can be replaced on its own.
 */
test('the contact picker of the new order modal can be replaced on its own', function (): void {
    $view = file_get_contents(
        __DIR__ . '/../../../resources/views/livewire/order/order-list.blade.php'
    );

    expect($view)->toContain("@section('create-order-modal.contact')");

    $section = Str::between($view, "@section('create-order-modal.contact')", '@show');

    expect($section)->toContain('wire:model="order.contact_id"')
        ->and($section)->not->toContain('order.address_invoice_id');
});

function createSupplierWithDeliveryAddress(): array
{
    $supplier = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);
    $invoiceAddress = Address::factory()->create([
        'contact_id' => $supplier->getKey(),
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $deliveryAddress = Address::factory()->create(['contact_id' => $supplier->getKey()]);
    $supplier->update([
        'delivery_address_id' => $deliveryAddress->getKey(),
        'invoice_address_id' => $invoiceAddress->getKey(),
        'main_address_id' => $invoiceAddress->getKey(),
    ]);

    return [$supplier, $deliveryAddress];
}

test('create dialog saves a purchase without delivery address', function (): void {
    [$supplier] = createSupplierWithDeliveryAddress();
    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Purchase,
        'is_active' => true,
    ]);

    Livewire::test(OrderList::class)
        ->set('order.order_type_id', $orderType->getKey())
        ->set('order.contact_id', $supplier->getKey())
        ->call('fetchContactData')
        ->assertSet('order.address_delivery_id', null)
        ->set('order.payment_type_id', PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey())
        ->set('order.price_list_id', PriceList::factory()->create()->getKey())
        ->set('order.language_id', $this->defaultLanguage->getKey())
        ->call('save')
        ->assertHasNoErrors();

    $order = Order::query()->where('order_type_id', $orderType->getKey())->first();

    expect($order)->not->toBeNull()
        ->and($order->address_delivery_id)->toBeNull();
});

test('create dialog prefills the delivery address of a sales order', function (): void {
    [$customer, $deliveryAddress] = createSupplierWithDeliveryAddress();

    Livewire::test(OrderList::class)
        ->set('order.order_type_id', OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey())
        ->set('order.contact_id', $customer->getKey())
        ->call('fetchContactData')
        ->assertSet('order.address_delivery_id', $deliveryAddress->getKey());
});

test('create dialog follows an order type chosen after the contact', function (): void {
    [$supplier, $deliveryAddress] = createSupplierWithDeliveryAddress();
    $otherAddress = Address::factory()->create(['contact_id' => $supplier->getKey()]);
    $createOrderType = fn (OrderTypeEnum $orderTypeEnum): int => OrderType::factory()
        ->create(['order_type_enum' => $orderTypeEnum, 'is_active' => true])
        ->getKey();

    Livewire::test(OrderList::class)
        ->set('order.contact_id', $supplier->getKey())
        ->call('fetchContactData')
        ->assertSet('order.address_delivery_id', $deliveryAddress->getKey())
        ->set('order.order_type_id', $createOrderType(OrderTypeEnum::Purchase))
        ->assertSet('order.address_delivery_id', null)
        ->set('order.order_type_id', $createOrderType(OrderTypeEnum::Order))
        ->assertSet('order.address_delivery_id', $deliveryAddress->getKey())
        ->set('order.address_delivery_id', $otherAddress->getKey())
        ->set('order.order_type_id', $createOrderType(OrderTypeEnum::Offer))
        ->assertSet('order.address_delivery_id', $otherAddress->getKey());
});

test('create dialog takes the payment type of the contact that matches the order type', function (): void {
    [$supplier] = createSupplierWithDeliveryAddress();
    $salesPaymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create(['is_sales' => true]);
    $purchasePaymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create(['is_purchase' => true]);
    $supplier->update([
        'payment_type_id' => $salesPaymentType->getKey(),
        'purchase_payment_type_id' => $purchasePaymentType->getKey(),
    ]);
    $createOrderType = fn (OrderTypeEnum $orderTypeEnum): int => OrderType::factory()
        ->create(['order_type_enum' => $orderTypeEnum, 'is_active' => true])
        ->getKey();

    Livewire::test(OrderList::class)
        ->set('order.order_type_id', $createOrderType(OrderTypeEnum::Purchase))
        ->set('order.contact_id', $supplier->getKey())
        ->call('fetchContactData')
        ->assertSet('order.payment_type_id', $purchasePaymentType->getKey())
        ->set('order.order_type_id', $createOrderType(OrderTypeEnum::Order))
        ->assertSet('order.payment_type_id', $salesPaymentType->getKey())
        ->set('order.order_type_id', $createOrderType(OrderTypeEnum::PurchaseRefund))
        ->assertSet('order.payment_type_id', $purchasePaymentType->getKey());
});

test('selected actions pass x-cloak as a named attribute', function (): void {
    $actions = invade(Livewire::test(OrderList::class)->instance())->getSelectedActions();

    foreach ($actions as $action) {
        expect($action->attributes)->not->toContain('x-cloak');
    }

    expect(collect($actions)->filter(fn ($action) => data_get($action->attributes, 'x-cloak') === true))
        ->toHaveCount(1);
});
