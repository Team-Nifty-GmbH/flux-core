<?php

use FluxErp\Actions\ContactBankConnection\CalculateContactBankConnectionBalance;
use FluxErp\Actions\Discount\CreateDiscount;
use FluxErp\Actions\Discount\DeleteDiscount;
use FluxErp\Actions\Discount\UpdateDiscount;
use FluxErp\Actions\Printing;
use FluxErp\Enums\CreditAccountPostingEnum;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Enums\RepeatableTypeEnum;
use FluxErp\Invokable\ProcessSubscriptionOrder;
use FluxErp\Livewire\Order\Order as OrderView;
use FluxErp\Models\Address;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Currency;
use FluxErp\Models\Discount;
use FluxErp\Models\EmailTemplate;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Schedule;
use FluxErp\Models\SerialNumberRange;
use FluxErp\Models\Tenant;
use FluxErp\Models\Transaction;
use FluxErp\Models\VatRate;
use FluxErp\States\Order\DeliveryState\Delivered;
use FluxErp\States\Order\Open;
use FluxErp\States\Order\PaymentState\Paid;
use FluxErp\States\Order\PaymentState\PartialPaid;
use FluxErp\View\Printing\Order\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->contact = Contact::factory()->create([
        'credit_line' => null,
        'has_delivery_lock' => false,
    ]);

    $this->address = Address::factory()->create([
        'contact_id' => $this->contact->id,
    ]);

    ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->id,
    ]);

    $currency = Currency::factory()->create();
    $vatRate = VatRate::factory()->create();

    $this->orderType = OrderType::factory()
        ->has(EmailTemplate::factory()->state(['model_type', 'order']), 'emailTemplate')
        ->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'print_layouts' => ['invoice'],
        ]);

    $paymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create();

    $priceList = PriceList::factory()->create();

    $this->order = Order::factory()
        ->has(OrderPosition::factory()
            ->for($vatRate)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'unit_gross_price' => 119,
                'total_gross_price' => 119,
                'total_base_gross_price' => 119,
                'total_net_price' => 100,
                'total_base_net_price' => 100,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->for($currency)
        ->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'language_id' => $this->defaultLanguage->id,
            'order_type_id' => $this->orderType->id,
            'payment_type_id' => $paymentType->id,
            'price_list_id' => $priceList->id,
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'address_delivery_id' => $this->address->id,
            'is_locked' => false,
        ]);

    $this->order->calculatePrices()->save();
});

test('address update events', function (): void {
    $newAddress = Address::factory()->create([
        'contact_id' => $this->contact->id,
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('order.address_delivery_id', $newAddress->id)
        ->assertOk()
        ->assertSet('order.address_delivery_id', $newAddress->id);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('order.address_invoice_id', $newAddress->id)
        ->assertOk()
        ->assertSet('order.address_invoice_id', $newAddress->id)
        ->assertSet('order.contact_id', $newAddress->contact_id)
        ->assertSet('order.tenant_id', $newAddress->getTenantId());
});

test('create and manage discount', function (): void {
    $discountName = 'Test Discount';

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertSet('order.discounts', [])
        ->call('editDiscount')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSee('edit-discount')
        ->assertSet('discount.is_percentage', true)
        ->set('discount.name', $discountName)
        ->set('discount.discount', 10)
        ->call('saveDiscount')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertReturned(true)
        ->assertNotSet('order.discounts', []);

    $this->assertDatabaseHas('discounts', [
        'model_type' => 'order',
        'model_id' => $this->order->id,
        'name' => $discountName,
        'discount' => bcdiv(10, 100),
        'order_column' => 1,
        'is_percentage' => 1,
    ]);

    $discount = Discount::where('model_id', $this->order->id)->first();

    $component
        ->call('editDiscount', $discount)
        ->assertOk()
        ->assertSet('discount.id', $discount->id)
        ->assertSet('discount.name', $discountName)
        ->set('discount.discount', 15)
        ->call('saveDiscount')
        ->assertOk()
        ->assertReturned(true);

    $component
        ->call('deleteDiscount', $discount)
        ->assertOk()
        ->assertHasNoErrors();

    $this->assertSoftDeleted('discounts', ['id' => $discount->id]);
});

test('discounts of a locked order cannot be changed', function (): void {
    $discount = CreateDiscount::make([
        'model_type' => morph_alias(Order::class),
        'model_id' => $this->order->getKey(),
        'discount' => 0.1,
        'is_percentage' => true,
    ])->validate()->execute();

    $this->order->update(['is_locked' => true]);

    CreateDiscount::assertValidationErrors([
        'model_type' => morph_alias(Order::class),
        'model_id' => $this->order->getKey(),
        'discount' => 0.2,
        'is_percentage' => true,
    ], 'is_locked');
    CreateDiscount::assertValidationErrors([
        'model_type' => morph_alias(OrderPosition::class),
        'model_id' => $this->order->orderPositions()->value('id'),
        'discount' => 0.2,
        'is_percentage' => true,
    ], 'is_locked');
    UpdateDiscount::assertValidationErrors([
        'id' => $discount->getKey(),
        'discount' => 0.2,
    ], 'is_locked');
    DeleteDiscount::assertValidationErrors(['id' => $discount->getKey()], 'is_locked');
});

test('recalculating totals leaves a locked order untouched', function (): void {
    $this->order->update(['is_locked' => true]);
    Discount::factory()->create([
        'model_type' => morph_alias(Order::class),
        'model_id' => $this->order->getKey(),
        'discount' => 0.5,
        'is_percentage' => true,
    ]);
    $totalGrossPrice = $this->order->refresh()->total_gross_price;

    Livewire::test(OrderView::class, ['id' => $this->order->getKey()])
        ->call('recalculateOrderTotals')
        ->assertOk();

    expect($this->order->refresh()->total_gross_price)->toEqual($totalGrossPrice);
});

test('create documents', function (): void {
    Storage::fake();

    $this->order->update(['is_locked' => false, 'invoice_number' => null]);

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id]);
    $componentId = strtolower($component->id());

    $component
        ->assertSet('order.invoice_number', null)
        ->call('openCreateDocumentsModal')
        ->assertExecutesJs("\$tsui.open.modal('create-documents-$componentId')")
        ->assertSet('printLayouts', [
            ['layout' => 'invoice', 'label' => 'Invoice', 'is_printable' => true],
        ])
        ->set([
            'selectedPrintLayouts' => [
                'download' => ['invoice'],
            ],
        ])
        ->call('createDocuments')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertNotSet('order.invoice_number', null);

    $invoice = $this->order->invoice();
    expect($invoice?->getPath())->not->toBeNull();
});

test('saving keeps the invoice state booked while the order was open', function (): void {
    Storage::fake();

    $this->order->update(['is_locked' => false, 'invoice_number' => null]);

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertSet('order.invoice_number', null);

    Printing::make([
        'model_type' => morph_alias(Order::class),
        'model_id' => $this->order->getKey(),
        'view' => 'invoice',
    ])
        ->validate()
        ->execute();

    $invoiced = $this->order->refresh();
    $state = (string) $invoiced->state;
    $nextReminderDate = $invoiced->payment_reminder_next_date?->toDateString();

    expect($invoiced->invoice_number)->not->toBeNull()
        ->and($state)->toBe(Open::$name)
        ->and($nextReminderDate)->not->toBeNull();

    $component
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    $saved = $this->order->refresh();
    expect((string) $saved->state)->toBe($state)
        ->and($saved->payment_reminder_next_date?->toDateString())->toBe($nextReminderDate);
});

test('saving a locked order still writes what the user changed', function (): void {
    $this->order->update(['is_locked' => true, 'payment_reminder_next_date' => now()->addDays(3)]);
    $nextReminderDate = now()->addDays(10)->toDateString();

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('order.payment_reminder_next_date', $nextReminderDate)
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->order->refresh()->payment_reminder_next_date?->toDateString())->toBe($nextReminderDate);
});

test('saving keeps users assigned while the order was open', function (): void {
    $component = Livewire::test(OrderView::class, ['id' => $this->order->id]);

    $this->order->users()->sync([$this->user->getKey()]);

    $component
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->order->users()->pluck('users.id')->all())->toBe([$this->user->getKey()]);
});

test('the invoice preview carries what the lightbox needs', function (): void {
    Storage::fake();
    $this->freezeSecond();

    $this->order->update(['is_locked' => false, 'invoice_number' => null]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('openCreateDocumentsModal')
        ->set([
            'selectedPrintLayouts' => [
                'download' => ['invoice'],
            ],
        ])
        ->call('createDocuments')
        ->assertHasNoErrors();

    $invoice = $this->order->invoice();

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertSet('order.invoice', [
            'url' => $invoice->getUrl(),
            'mime_type' => $invoice->mime_type,
            'name' => $invoice->name,
        ]);
});

test('an order loaded twice gets only one invoice number', function (): void {
    $first = Order::query()->whereKey($this->order->getKey())->first();
    $second = Order::query()->whereKey($this->order->getKey())->first();

    (new Invoice($first))->beforePrinting();
    $currentNumber = SerialNumberRange::query()
        ->where('type', 'invoice_number')
        ->value('current_number');

    DB::transaction(fn () => (new Invoice($second))->beforePrinting());

    expect($second->invoice_number)->toBe($first->invoice_number)
        ->and($second->invoice_date)->not->toBeNull()
        ->and($second->is_locked)->toBeTrue()
        ->and($this->order->refresh()->invoice_number)->toBe($first->invoice_number)
        ->and(SerialNumberRange::query()->where('type', 'invoice_number')->value('current_number'))
        ->toBe($currentNumber);
});

test('create documents with delivery lock fails', function (): void {
    $this->order->update(['is_locked' => false, 'invoice_number' => null]);
    $this->contact->update(['has_delivery_lock' => true, 'credit_line' => 1]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertSet('order.invoice_number', null)
        ->call('openCreateDocumentsModal')
        ->set([
            'selectedPrintLayouts' => [
                'download' => ['invoice'],
            ],
        ])
        ->call('createDocuments')
        ->assertOk()
        ->assertReturned(null)
        ->assertHasErrors(['has_contact_delivery_lock', 'balance'])
        ->assertSet('order.invoice_number', null);

    expect($this->order->refresh()->invoice_number)->toBeNull();
});

test('delete locked order fails', function (): void {
    $this->order->update(['is_locked' => true]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('delete')
        ->assertOk()
        ->assertNoRedirect()
        ->assertHasErrors(['order.is_locked']);
});

test('delete order successful', function (): void {
    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('delete')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertRedirectToRoute('orders.orders');

    $this->assertSoftDeleted('orders', ['id' => $this->order->id]);
    $this->assertSoftDeleted('order_positions', ['order_id' => $this->order->id]);
});

test('fetch contact data', function (): void {
    $newContact = Contact::factory()->create();

    $newAddress = Address::factory()->create([
        'contact_id' => $newContact->id,
    ]);

    $newContact->update([
        'delivery_address_id' => $newAddress->id,
        'invoice_address_id' => $newAddress->id,
        'main_address_id' => $newAddress->id,
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('order.contact_id', $newContact->id)
        ->call('fetchContactData')
        ->assertOk()
        ->assertSet('order.tenant_id', $newContact->getTenantId())
        ->assertSet('order.address_invoice_id', $newContact->invoice_address_id)
        ->assertSet('order.address_delivery_id', $newContact->delivery_address_id);
});

test('a purchase order is delivered to the tenant, not to the supplier', function (): void {
    $supplier = Contact::factory()->create();

    $supplierAddress = Address::factory()->create([
        'contact_id' => $supplier->id,
    ]);

    $supplier->update([
        'delivery_address_id' => $supplierAddress->id,
        'invoice_address_id' => $supplierAddress->id,
        'main_address_id' => $supplierAddress->id,
    ]);

    $this->order->update([
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Purchase,
            'is_active' => true,
        ])->getKey(),
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('order.contact_id', $supplier->id)
        ->call('fetchContactData')
        ->assertOk()
        ->assertSet('order.address_invoice_id', $supplier->invoice_address_id)
        ->assertSet('order.address_delivery_id', null);
});

test('changing the contact in the replicate dialog fills the replicate form', function (): void {
    $newContact = Contact::factory()->create();

    $invoiceAddress = Address::factory()->create([
        'contact_id' => $newContact->getKey(),
    ]);

    $deliveryAddress = Address::factory()->create([
        'contact_id' => $newContact->getKey(),
    ]);

    $newContact->update([
        'delivery_address_id' => $deliveryAddress->getKey(),
        'invoice_address_id' => $invoiceAddress->getKey(),
        'main_address_id' => $invoiceAddress->getKey(),
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->getKey()])
        ->call('replicate')
        ->set('replicateOrder.contact_id', $newContact->getKey())
        ->call('fetchContactData', true)
        ->assertOk()
        ->assertSet('replicateOrder.address_invoice_id', $invoiceAddress->getKey())
        ->assertSet('replicateOrder.address_delivery_id', $deliveryAddress->getKey())
        ->assertSet('order.contact_id', $this->order->contact_id);
});

test('replicating into a purchase order type clears the delivery address on contact change', function (): void {
    $supplier = Contact::factory()->create();

    $supplierAddress = Address::factory()->create([
        'contact_id' => $supplier->getKey(),
    ]);

    $supplier->update([
        'delivery_address_id' => $supplierAddress->getKey(),
        'invoice_address_id' => $supplierAddress->getKey(),
        'main_address_id' => $supplierAddress->getKey(),
    ]);

    $purchaseOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Purchase,
        'is_active' => true,
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->getKey()])
        ->call('replicate')
        ->set('replicateOrder.order_type_id', $purchaseOrderType->getKey())
        ->set('replicateOrder.contact_id', $supplier->getKey())
        ->call('fetchContactData', true)
        ->assertOk()
        ->assertSet('replicateOrder.address_invoice_id', $supplier->invoice_address_id)
        ->assertSet('replicateOrder.address_delivery_id', null);
});

test('a purchase order takes the purchase payment type of the supplier on contact change', function (): void {
    $salesPaymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['is_sales' => true]);
    $purchasePaymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['is_purchase' => true]);
    $supplier = Contact::factory()->create([
        'payment_type_id' => $salesPaymentType->getKey(),
        'purchase_payment_type_id' => $purchasePaymentType->getKey(),
    ]);
    $supplierAddress = Address::factory()->create([
        'contact_id' => $supplier->getKey(),
    ]);
    $supplier->update([
        'invoice_address_id' => $supplierAddress->getKey(),
        'main_address_id' => $supplierAddress->getKey(),
    ]);

    $this->order->update([
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Purchase,
            'is_active' => true,
        ])->getKey(),
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->getKey()])
        ->set('order.contact_id', $supplier->getKey())
        ->call('fetchContactData')
        ->assertOk()
        ->assertSet('order.payment_type_id', $purchasePaymentType->getKey());
});

test('get additional model actions', function (): void {
    $this->order->update([
        'invoice_date' => now(),
    ]);

    OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id]);
    $actions = $component->instance()->getAdditionalModelActions();

    expect($actions)->not->toBeEmpty();
    expect($actions)->toHaveCount(4);

    $this->order->update(['invoice_date' => null]);

    OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::SplitOrder,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $actions = $component->instance()->getAdditionalModelActions();
    expect($actions)->not->toBeEmpty();
});

test('get tabs structure', function (): void {
    $component = Livewire::test(OrderView::class, ['id' => $this->order->id]);
    $tabs = $component->instance()->getTabs();

    expect($tabs)->toHaveCount(8);

    $expectedTabs = [
        'order.order-positions',
        'order.attachments',
        'order.texts',
        'order.accounting',
        'order.comments',
        'order.communications',
        'order.related',
        'order.activities',
    ];

    foreach ($tabs as $index => $tab) {
        expect($tab->component)->toEqual($expectedTabs[$index]);
    }
});

test('mount initializes order data', function (): void {
    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertSet('order.id', $this->order->id)
        ->assertSet('order.tenant_id', $this->order->tenant_id)
        ->assertSet('order.contact_id', $this->order->contact_id)
        ->assertSet('order.order_type_id', $this->order->order_type_id)
        ->assertSet('order.is_locked', false)
        ->call('$refresh');

    // Refresh to ensure data is loaded
    // Test the properties are arrays by checking they exist and are not null
    $component = Livewire::test(OrderView::class, ['id' => $this->order->id]);
    expect($component->get('availableStates'))->toBeArray();
    expect($component->get('states'))->toBeArray();
    expect($component->get('paymentStates'))->toBeArray();
    expect($component->get('deliveryStates'))->toBeArray();
});

test('order confirmation toggle', function (): void {
    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('order.is_confirmed', true)
        ->assertOk()
        ->assertHasNoErrors();

    expect($this->order->refresh()->is_confirmed)->toBeTrue();
});

test('order position with credit account', function (): void {
    Storage::fake();

    Currency::factory()->create(['is_default' => true]);

    $contact = Contact::factory()->create([
        'credit_line' => null,
        'has_delivery_lock' => false,
    ]);

    $creditAccount = ContactBankConnection::factory()
        ->has(Transaction::factory()->state([
            'amount' => 1000,
            'currency_id' => Currency::first()->getKey(),
            'value_date' => now(),
            'purpose' => 'Initial balance',
        ]))
        ->create([
            'contact_id' => $contact->getKey(),
            'is_credit_account' => true,
        ]);

    CalculateContactBankConnectionBalance::make([
        'id' => $creditAccount->getKey(),
    ])
        ->validate()
        ->execute();
    $creditAccount->refresh();

    expect(1000.00)->toEqual($creditAccount->balance);

    $vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $currency = Currency::factory()->create();

    $order = Order::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'currency_id' => $currency->getKey(),
        'contact_id' => $contact->getKey(),
        'address_invoice_id' => Address::factory()
            ->create([
                'contact_id' => $contact->getKey(),
            ])
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'payment_type_id' => PaymentType::factory()->create()->getKey(),
        'is_locked' => false,
        'invoice_number' => null,
    ]);

    $orderPosition = OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'credit_account_id' => $creditAccount->getKey(),
        'post_on_credit_account' => CreditAccountPostingEnum::Credit,
        'credit_amount' => 250.00,
        'amount' => 1,
        'unit_net_price' => 250.00,
        'unit_gross_price' => 297.50,
        'total_net_price' => 250.00,
        'total_gross_price' => 297.50,
        'total_base_net_price' => 250.00,
        'total_base_gross_price' => 297.50,
        'vat_price' => 47.50,
        'vat_rate_percentage' => 0.19,
        'is_alternative' => false,
        'is_free_text' => false,
    ]);

    $order->calculatePrices()->save();

    expect($orderPosition->credit_account_id)->not->toBeNull();
    expect($orderPosition->credit_account_id)->toEqual($creditAccount->id);
    expect($orderPosition->post_on_credit_account)->toEqual(CreditAccountPostingEnum::Credit);
    expect($orderPosition->credit_amount)->toEqual('250.00');

    expect($creditAccount->is_credit_account)->toBeTrue();
    expect($creditAccount->contact_id)->toEqual($contact->getKey());

    $initialBalance = $creditAccount->balance;

    $component = Livewire::test(OrderView::class, ['id' => $order->getKey()]);
    $componentId = strtolower($component->id());

    $component
        ->assertSet('order.invoice_number', null)
        ->call('openCreateDocumentsModal')
        ->assertExecutesJs("\$tsui.open.modal('create-documents-$componentId')")
        ->set([
            'selectedPrintLayouts' => [
                'download' => ['invoice'],
            ],
        ])
        ->call('createDocuments')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertNotSet('order.invoice_number', null);

    $creditAccount->refresh();

    expect($creditAccount->balance)->toEqual(bcadd($initialBalance, '250.00', 2));
});

test('order position with credit account debit', function (): void {
    Storage::fake();

    Currency::factory()->create(['is_default' => true]);

    $contact = Contact::factory()->create([
        'credit_line' => null,
        'has_delivery_lock' => false,
    ]);

    $creditAccount = ContactBankConnection::factory()
        ->has(Transaction::factory()->state([
            'amount' => 1000,
            'currency_id' => Currency::first()->getKey(),
            'value_date' => now(),
            'purpose' => 'Initial balance',
        ]))
        ->create([
            'contact_id' => $contact->getKey(),
            'is_credit_account' => true,
        ]);

    CalculateContactBankConnectionBalance::make([
        'id' => $creditAccount->getKey(),
    ])
        ->validate()
        ->execute();
    $creditAccount->refresh();

    expect(1000.00)->toEqual($creditAccount->balance);

    $vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $currency = Currency::factory()->create();

    $order = Order::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'currency_id' => $currency->getKey(),
        'contact_id' => $contact->getKey(),
        'address_invoice_id' => Address::factory()
            ->create([
                'contact_id' => $contact->getKey(),
            ])
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'payment_type_id' => PaymentType::factory()->create()->getKey(),
        'is_locked' => false,
        'invoice_number' => null,
    ]);

    $orderPosition = OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => $vatRate->getKey(),
        'credit_account_id' => $creditAccount->getKey(),
        'post_on_credit_account' => CreditAccountPostingEnum::Debit,
        'credit_amount' => 150.00,
        'amount' => 1,
        'unit_net_price' => 150.00,
        'unit_gross_price' => 178.50,
        'total_net_price' => 150.00,
        'total_gross_price' => 178.50,
        'total_base_net_price' => 150.00,
        'total_base_gross_price' => 178.50,
        'vat_price' => 28.50,
        'vat_rate_percentage' => 0.19,
        'is_alternative' => false,
        'is_free_text' => false,
    ]);

    $order->calculatePrices()->save();

    expect($orderPosition->credit_account_id)->not->toBeNull();
    expect($orderPosition->credit_account_id)->toEqual($creditAccount->id);
    expect($orderPosition->post_on_credit_account)->toEqual(CreditAccountPostingEnum::Debit);
    expect($orderPosition->credit_amount)->toEqual('150.00');

    expect($creditAccount->is_credit_account)->toBeTrue();
    expect($creditAccount->contact_id)->toEqual($contact->getKey());

    $initialBalance = $creditAccount->balance;

    $component = Livewire::test(OrderView::class, ['id' => $order->getKey()]);
    $componentId = strtolower($component->id());

    $component
        ->assertSet('order.invoice_number', null)
        ->call('openCreateDocumentsModal')
        ->assertExecutesJs("\$tsui.open.modal('create-documents-$componentId')")
        ->set([
            'selectedPrintLayouts' => [
                'download' => ['invoice'],
            ],
        ])
        ->call('createDocuments')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertNotSet('order.invoice_number', null);

    $creditAccount->refresh();

    expect($creditAccount->balance)->toEqual(bcsub($initialBalance, '150.00', 2));
});

test('recalculate order totals', function (): void {
    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('recalculateOrderTotals')
        ->assertOk()
        ->assertNotSet('order.total_net_price', 0)
        ->assertNotSet('order.total_gross_price', 0);
});

test('recalculating the totals keeps unsaved header changes', function (): void {
    $component = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('order.header', 'Changed header');

    $this->order->orderPositions()->first()->update([
        'amount' => 2,
        'total_net_price' => 200,
        'total_base_net_price' => 200,
        'total_gross_price' => 238,
        'total_base_gross_price' => 238,
    ]);

    $component
        ->call('recalculateOrderTotals')
        ->assertSet('order.header', 'Changed header')
        ->assertSet('order.total_net_price', $this->order->refresh()->total_net_price)
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->order->refresh()->header)->toBe('Changed header')
        ->and(bccomp($this->order->total_net_price, 200))->toBe(0);
});

test('recalculating the totals shows totals another session already stored', function (): void {
    $component = Livewire::test(OrderView::class, ['id' => $this->order->id]);

    $this->order->orderPositions()->first()->update([
        'amount' => 2,
        'total_net_price' => 200,
        'total_base_net_price' => 200,
        'total_gross_price' => 238,
        'total_base_gross_price' => 238,
    ]);
    $this->order->refresh()->calculatePrices()->save();

    $component
        ->call('recalculateOrderTotals')
        ->assertSet('order.total_net_price', $this->order->refresh()->total_net_price)
        ->assertSet('order.total_gross_price', $this->order->total_gross_price);
});

test('recalculating the totals of an invoiced order updates its payment state', function (): void {
    $this->order->update(['invoice_number' => 'INV-1001']);
    $this->order->refresh()->calculatePrices()->save();

    $transaction = Transaction::factory()->create([
        'currency_id' => $this->order->currency_id,
        'amount' => $this->order->total_gross_price,
    ]);
    $this->order->transactions()->attach($transaction->getKey(), [
        'amount' => $this->order->total_gross_price,
        'is_accepted' => true,
    ]);

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(Paid::class);

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id]);

    $this->order->orderPositions()->first()->update([
        'amount' => 2,
        'total_net_price' => 200,
        'total_base_net_price' => 200,
        'total_gross_price' => 238,
        'total_base_gross_price' => 238,
    ]);

    $component
        ->call('recalculateOrderTotals')
        ->assertOk()
        ->assertSet('order.payment_state', PartialPaid::getMorphClass());

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(PartialPaid::class);
});

test('render view data', function (): void {
    $component = Livewire::test(OrderView::class, ['id' => $this->order->id]);
    $viewData = $component->instance()->render()->getData();

    expect($viewData)->toHaveKey('additionalModelActions');
    expect($viewData)->toHaveKey('priceLists');
    expect($viewData)->toHaveKey('paymentTypes');
    expect($viewData)->toHaveKey('languages');
    expect($viewData)->toHaveKey('tenants');
    expect($viewData)->toHaveKey('frequencies');
    expect($viewData)->toHaveKey('contactBankConnections');
    expect($viewData)->toHaveKey('vatRates');

    expect($viewData['priceLists'])->toBeArray();
    expect($viewData['paymentTypes'])->toBeArray();
    expect($viewData['languages'])->toBeArray();
    expect($viewData['tenants'])->toBeArray();
    expect($viewData['frequencies'])->toBeArray();
    expect($viewData['contactBankConnections'])->toBeArray();
    expect($viewData['vatRates'])->toBeArray();
});

test('bank connection options fall back to the account number as label', function (): void {
    $ibanConnection = ContactBankConnection::factory()->create([
        'contact_id' => $this->order->contact_id,
        'iban' => 'AT611904300234573201',
    ]);
    $accountConnection = ContactBankConnection::factory()->create([
        'contact_id' => $this->order->contact_id,
        'iban' => null,
        'account_number' => '123456789',
    ]);

    $options = collect(
        Livewire::test(OrderView::class, ['id' => $this->order->id])
            ->instance()
            ->render()
            ->getData()['contactBankConnections']
    )->keyBy('id');

    expect(data_get($options, $ibanConnection->getKey() . '.label'))->toBe('AT611904300234573201')
        ->and(data_get($options, $accountConnection->getKey() . '.label'))->toBe('123456789');
});

test('renders subscription order view', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertOk()
        ->assertViewIs('flux::livewire.order.subscription')
        ->assertViewHas('canCreateCancellationConfirmation', false);
});

test('subscription view offers cancellation confirmation when print layout is enabled', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
        'is_active' => true,
        'is_hidden' => false,
        'print_layouts' => ['cancellation-confirmation'],
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertOk()
        ->assertViewIs('flux::livewire.order.subscription')
        ->assertViewHas('canCreateCancellationConfirmation', true);
});

test('renders successfully', function (): void {
    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertOk()
        ->assertViewIs('flux::livewire.order.order')
        ->assertSet('order.id', $this->order->id)
        ->assertSet('tab', 'order.order-positions');
});

test('reorder discount', function (): void {
    $discount1 = Discount::factory()->create([
        'model_type' => morph_alias(Order::class),
        'model_id' => $this->order->id,
        'order_column' => 1,
    ]);

    $discount2 = Discount::factory()->create([
        'model_type' => morph_alias(Order::class),
        'model_id' => $this->order->id,
        'order_column' => 2,
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('reOrderDiscount', $discount1, 1) // Move to position 2
        ->assertOk()
        ->assertReturned(true);

    expect($discount1->refresh()->order_column)->toEqual(2);
    expect($discount2->refresh()->order_column)->toEqual(1);
});

test('replicate order', function (): void {
    OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update([
        'is_locked' => true,
        'invoice_number' => 'INV-' . Str::uuid(),
    ]);

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('replicate')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertExecutesJs("\$tsui.open.modal('replicate-order')")
        ->call('saveReplicate')
        ->assertOk()
        ->assertHasNoErrors();

    $replicatedOrder = Order::query()->whereKey($component->get('replicateOrder.id'))->first();

    expect($replicatedOrder->orderPositions()->count())->toEqual($this->order->orderPositions()->count());
    expect($replicatedOrder->invoice_number)->toBeNull();
    expect($replicatedOrder->is_locked)->toBeFalse();
    expect($replicatedOrder->parent_id)->toBeNull();
    expect($replicatedOrder->created_from_id)->toEqual($this->order->id);
    $this->assertNotEquals($replicatedOrder->order_number, $this->order->order_number);
});

test('replicate dialog clears the delivery address when switching to a purchase', function (): void {
    $purchaseType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Purchase,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('replicate')
        ->assertSet('replicateOrder.address_delivery_id', $this->order->address_delivery_id)
        ->set('replicateOrder.order_type_id', $purchaseType->getKey())
        ->assertSet('replicateOrder.address_delivery_id', null)
        ->call('saveReplicate')
        ->assertHasNoErrors();

    expect(Order::query()->whereKey($component->get('replicateOrder.id'))->value('address_delivery_id'))->toBeNull();
});

test('replicate dialog fills the delivery address when switching away from a purchase', function (): void {
    $deliveryAddress = Address::factory()->create(['contact_id' => $this->contact->getKey()]);
    $this->contact->update(['delivery_address_id' => $deliveryAddress->getKey()]);
    $this->order->update([
        'address_delivery_id' => null,
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Purchase, 'is_active' => true])
            ->getKey(),
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('replicate')
        ->assertSet('replicateOrder.address_delivery_id', null)
        ->set('replicateOrder.order_type_id', OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey())
        ->assertSet('replicateOrder.address_delivery_id', $deliveryAddress->getKey());
});

test('replicate dialog keeps a chosen delivery address between sales types', function (): void {
    $chosenAddress = Address::factory()->create(['contact_id' => $this->contact->getKey()]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('replicate')
        ->set('replicateOrder.address_delivery_id', $chosenAddress->getKey())
        ->set('replicateOrder.order_type_id', OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Offer, 'is_active' => true])
            ->getKey())
        ->assertSet('replicateOrder.address_delivery_id', $chosenAddress->getKey());
});

test('save locked order uses update locked action', function (): void {
    $newCommission = 'Updated commission for locked order';
    $originalInvoiceNumber = 'INVOICE-123';

    $this->order->update([
        'is_locked' => true,
        'invoice_number' => $originalInvoiceNumber,
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('order.commission', $newCommission)
        ->set('order.invoice_number', 'SHOULD-NOT-CHANGE')
        ->call('save')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertReturned(true);

    $this->order->refresh();
    expect($this->order->commission)->toEqual($newCommission);
    expect($this->order->invoice_number)->toEqual($originalInvoiceNumber);
});

test('save order updates successfully', function (): void {
    $newCommission = 'Updated commission';

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('order.commission', $newCommission)
        ->call('save')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertReturned(true);

    expect($this->order->refresh()->commission)->toEqual($newCommission);
});

test('save states', function (): void {
    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('order.state', Open::class)
        ->set('order.payment_state', Paid::class)
        ->set('order.delivery_state', Delivered::class)
        ->call('saveStates')
        ->assertOk()
        ->assertHasNoErrors();
});

test('subscription schedule functionality', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
    ]);

    $targetOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set([
            'schedule.parameters.orderTypeId' => $targetOrderType->id,
            'schedule.parameters.orderId' => $this->order->id,
            'schedule.cron.methods.basic' => 'monthlyOn',
            'schedule.cron.parameters.basic' => ['1', '00:00', null],
        ])
        ->assertSet('schedule.id', null)
        ->call('saveSchedule')
        ->assertReturned(true)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertNotSet('schedule.id', null);

    $this->assertDatabaseHas('schedules', [
        'class' => ProcessSubscriptionOrder::class,
        'type' => 'invokable',
        'parameters->orderId' => $this->order->id,
        'parameters->orderTypeId' => $targetOrderType->id,
        'is_active' => 1,
    ]);
});

test('reselecting the same frequency keeps month and day', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    $schedule = Schedule::query()->create([
        'name' => 'ProcessSubscriptionOrder',
        'class' => ProcessSubscriptionOrder::class,
        'type' => 'invokable',
        'cron' => [
            'methods' => ['basic' => 'yearlyOn', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => [1, 24, '06:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'parameters' => ['orderId' => $this->order->id],
        'is_active' => true,
    ]);

    $schedule->orders()->attach($this->order->id);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertSet('schedule.cron.parameters.basic', [1, 24, '06:00'])
        ->set('schedule.cron.methods.basic', 'yearlyOn')
        ->assertSet('schedule.cron.parameters.basic', [1, 24, '06:00'])
        ->set('schedule.cron.methods.basic', 'monthlyOn')
        ->assertSet('schedule.cron.parameters.basic', [1, '00:00']);
});

test('cancel subscription immediately deactivates schedule', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
    ]);

    $targetOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set([
            'schedule.parameters.orderTypeId' => $targetOrderType->id,
            'schedule.parameters.orderId' => $this->order->id,
            'schedule.cron.methods.basic' => 'monthlyOn',
            'schedule.cron.parameters.basic' => ['1', '00:00', null],
        ])
        ->call('saveSchedule')
        ->assertReturned(true)
        ->assertOk()
        ->assertHasNoErrors();

    $scheduleId = $component->get('schedule.id');

    $component
        ->call('cancelSubscription', 'immediate')
        ->assertReturned(true)
        ->assertOk()
        ->assertHasNoErrors();

    $schedule = Schedule::query()->whereKey($scheduleId)->first();
    expect($schedule)
        ->is_active->toBeFalse()
        ->and($schedule->ends_at)->not->toBeNull();
});

test('cancel subscription next period sets ends_at to due date', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
    ]);

    $targetOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set([
            'schedule.parameters.orderTypeId' => $targetOrderType->id,
            'schedule.parameters.orderId' => $this->order->id,
            'schedule.cron.methods.basic' => 'monthlyOn',
            'schedule.cron.parameters.basic' => ['1', '00:00', null],
        ])
        ->call('saveSchedule')
        ->assertReturned(true)
        ->assertOk()
        ->assertHasNoErrors();

    $scheduleId = $component->get('schedule.id');

    $dueAt = now()->addMonth();
    Schedule::query()->whereKey($scheduleId)->update(['due_at' => $dueAt]);

    $component
        ->call('cancelSubscription', 'next_period')
        ->assertReturned(true)
        ->assertOk()
        ->assertHasNoErrors();

    $schedule = Schedule::query()->whereKey($scheduleId)->first();
    expect($schedule)
        ->is_active->toBeTrue()
        ->and($schedule->ends_at->toDateTimeString())->toBe($dueAt->toDateTimeString());
});

test('cancel subscription with send email opens the mail dialog', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
        'is_active' => true,
        'is_hidden' => false,
        'print_layouts' => ['cancellation-confirmation'],
    ]);

    $targetOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set([
            'schedule.parameters.orderTypeId' => $targetOrderType->id,
            'schedule.parameters.orderId' => $this->order->id,
            'schedule.cron.methods.basic' => 'monthlyOn',
            'schedule.cron.parameters.basic' => ['1', '00:00', null],
        ])
        ->call('saveSchedule')
        ->assertReturned(true);

    $component
        ->call('cancelSubscription', 'immediate', true, true)
        ->assertReturned(true)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertDispatched('createFromSession');
});

test('cancel subscription generating document only does not open the mail dialog', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
        'is_active' => true,
        'is_hidden' => false,
        'print_layouts' => ['cancellation-confirmation'],
    ]);

    $targetOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    $component = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set([
            'schedule.parameters.orderTypeId' => $targetOrderType->id,
            'schedule.parameters.orderId' => $this->order->id,
            'schedule.cron.methods.basic' => 'monthlyOn',
            'schedule.cron.parameters.basic' => ['1', '00:00', null],
        ])
        ->call('saveSchedule')
        ->assertReturned(true);

    $component
        ->call('cancelSubscription', 'immediate', true, false)
        ->assertReturned(true)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertNotDispatched('createFromSession');
});

test('switch tabs', function (): void {
    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertSet('tab', 'order.order-positions')
        ->set('tab', 'order.attachments')
        ->assertSet('tab', 'order.attachments')
        ->set('tab', 'order.texts')
        ->assertSet('tab', 'order.texts')
        ->set('tab', 'order.accounting')
        ->assertSet('tab', 'order.accounting')
        ->set('tab', 'order.comments')
        ->assertSet('tab', 'order.comments')
        ->set('tab', 'order.related')
        ->assertSet('tab', 'order.related')
        ->set('tab', 'order.activities')
        ->assertSet('tab', 'order.activities');
});

test('toggle lock functionality', function (): void {
    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertSet('order.is_locked', false)
        ->call('toggleLock')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('order.is_locked', true);

    expect($this->order->refresh()->is_locked)->toBeTrue();
});

test('vat calculation prevents negative amounts', function (): void {
    // Test that flat discounts don't create negative amounts
    $vatRate19 = VatRate::factory()->create(['rate_percentage' => 0.19]);

    $order = Order::factory()
        ->has(OrderPosition::factory()
            ->for($vatRate19)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'total_base_net_price' => 100,
                'total_net_price' => 100,
                'vat_rate_percentage' => 0.19,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'language_id' => $this->defaultLanguage->id,
            'order_type_id' => $this->orderType->id,
            'currency_id' => Currency::factory()->create()->id,
            'contact_id' => $contact = Contact::factory()->create()->id,
            'address_invoice_id' => Address::factory()->create(['contact_id' => $contact])->id,
            'price_list_id' => PriceList::factory()->create()->id,
            'payment_type_id' => PaymentType::factory()->create()->id,
        ]);

    // Add flat discount larger than order total
    $order->discounts()->create([
        'discount' => 150, // More than the 100 order total
        'is_percentage' => false,
        'order_column' => 1,
    ]);

    $order->calculatePrices()->save();

    // Should be 0, not negative
    expect($order->total_net_price)->toEqual('0.00');

    $vat19 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.1900000000');
    expect($vat19['total_net_price'])->toEqual('0.00');
    expect($vat19['total_vat_price'])->toEqual('0.00');
});

test('vat calculation with combined discounts', function (): void {
    // Test complex scenario: position discount + percentage header + flat header
    $vatRate7 = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $vatRate19 = VatRate::factory()->create(['rate_percentage' => 0.19]);

    $order = Order::factory()
        ->has(OrderPosition::factory()
            ->for($vatRate19)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'total_base_net_price' => 100,
                'total_net_price' => 50, // 50% position discount
                'discount_percentage' => 0.5,
                'vat_rate_percentage' => 0.19,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->has(OrderPosition::factory()
            ->for($vatRate7)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'total_base_net_price' => 100,
                'total_net_price' => 100, // no position discount
                'vat_rate_percentage' => 0.07,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'language_id' => $this->defaultLanguage->id,
            'order_type_id' => $this->orderType->id,
            'currency_id' => Currency::factory()->create()->id,
            'contact_id' => $contact = Contact::factory()->create()->id,
            'address_invoice_id' => Address::factory()->create(['contact_id' => $contact])->id,
            'price_list_id' => PriceList::factory()->create()->id,
            'payment_type_id' => PaymentType::factory()->create()->id,
        ]);

    // Add 50% header discount first
    $order->discounts()->create([
        'discount' => 0.5,
        'is_percentage' => true,
        'order_column' => 1,
    ]);

    // Add 37.50 flat discount after percentage
    $order->discounts()->create([
        'discount' => 37.5,
        'is_percentage' => false,
        'order_column' => 2,
    ]);

    $order->calculatePrices()->save();

    expect($order->total_net_price)->toEqual('37.50');

    // After 50% header: 19% = 25, 7% = 50, total = 75
    // After 37.50 flat: proportional distribution of remaining 37.50
    $vat19 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.1900000000');
    $vat7 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.0700000000');

    // 19% portion: 25/75 * 37.50 = 12.50
    expect($vat19['total_net_price'])->toEqual('12.50');
    expect($vat19['total_vat_price'])->toEqual('2.37');

    // 7% portion: 50/75 * 37.50 = 25.00
    expect($vat7['total_net_price'])->toEqual('25.00');
    expect($vat7['total_vat_price'])->toEqual('1.75');
});

test('vat calculation with flat header discount', function (): void {
    // Create order with flat amount header discount
    $vatRate7 = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $vatRate19 = VatRate::factory()->create(['rate_percentage' => 0.19]);

    $order = Order::factory()
        ->has(OrderPosition::factory()
            ->for($vatRate19)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'total_base_net_price' => 100,
                'total_net_price' => 50, // 50% position discount
                'discount_percentage' => 0.5,
                'vat_rate_percentage' => 0.19,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->has(OrderPosition::factory()
            ->for($vatRate7)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'total_base_net_price' => 100,
                'total_net_price' => 100, // no position discount
                'vat_rate_percentage' => 0.07,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'language_id' => $this->defaultLanguage->id,
            'order_type_id' => $this->orderType->id,
            'currency_id' => Currency::factory()->create()->id,
            'contact_id' => $contact = Contact::factory()->create()->id,
            'address_invoice_id' => Address::factory()->create(['contact_id' => $contact])->id,
            'price_list_id' => PriceList::factory()->create()->id,
            'payment_type_id' => PaymentType::factory()->create()->id,
        ]);

    // Add 37.50 flat header discount (25% of 150)
    $order->discounts()->create([
        'discount' => 37.5,
        'is_percentage' => false,
        'order_column' => 1,
    ]);

    $order->calculatePrices()->save();

    expect($order->total_net_price)->toEqual('112.50');

    // Check proportional distribution of flat discount
    $vat19 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.1900000000');
    $vat7 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.0700000000');

    // 19% portion: 50/150 * 112.50 = 37.50
    expect($vat19['total_net_price'])->toEqual('37.50');
    expect($vat19['total_vat_price'])->toEqual('7.12');

    // 7% portion: 100/150 * 112.50 = 75.00
    expect($vat7['total_net_price'])->toEqual('75.00');
    expect($vat7['total_vat_price'])->toEqual('5.25');
});

test('vat calculation with floating point precision', function (): void {
    // Test with values that typically cause floating point issues
    $vatRate19 = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $vatRate7 = VatRate::factory()->create(['rate_percentage' => 0.07]);

    $order = Order::factory()
        ->has(OrderPosition::factory()
            ->for($vatRate19)
            ->state([
                'amount' => 1,
                'unit_net_price' => 0.1,  // Problematic floating point value
                'total_base_net_price' => 0.1,
                'total_net_price' => 0.1,
                'vat_rate_percentage' => 0.19,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->has(OrderPosition::factory()
            ->for($vatRate19)
            ->state([
                'amount' => 1,
                'unit_net_price' => 0.2,  // Another problematic value
                'total_base_net_price' => 0.2,
                'total_net_price' => 0.2,
                'vat_rate_percentage' => 0.19,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->has(OrderPosition::factory()
            ->for($vatRate7)
            ->state([
                'amount' => 1,
                'unit_net_price' => 0.3,  // 0.1 + 0.2 = 0.3 is a classic floating point problem
                'total_base_net_price' => 0.3,
                'total_net_price' => 0.3,
                'vat_rate_percentage' => 0.07,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'language_id' => $this->defaultLanguage->id,
            'order_type_id' => $this->orderType->id,
            'currency_id' => Currency::factory()->create()->id,
            'contact_id' => $contact = Contact::factory()->create()->id,
            'address_invoice_id' => Address::factory()->create(['contact_id' => $contact])->id,
            'price_list_id' => PriceList::factory()->create()->id,
            'payment_type_id' => PaymentType::factory()->create()->id,
        ]);

    // Add a flat discount that would cause rounding issues
    $order->discounts()->create([
        'discount' => 0.17,  // Discount that doesn't divide evenly
        'is_percentage' => false,
        'order_column' => 1,
    ]);

    $order->calculatePrices()->save();

    // Total should be 0.60 - 0.17 = 0.43
    expect($order->total_net_price)->toEqual('0.43');

    $vat19 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.1900000000');
    $vat7 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.0700000000');

    // Check that proportional distribution works correctly with bcmath
    // 19% group had 0.30 out of 0.60 = 50%
    // So they get 50% of 0.43 = 0.215
    expect($vat19['total_net_price'])->toEqual('0.22');
    // Rounded from 0.215
    expect($vat19['total_vat_price'])->toEqual('0.04');

    // 0.22 * 0.19 = 0.0418
    // 7% group had 0.30 out of 0.60 = 50%
    // So they get 50% of 0.43 = 0.215
    expect($vat7['total_net_price'])->toEqual('0.22');
    // Rounded from 0.215
    expect($vat7['total_vat_price'])->toEqual('0.02');
    // 0.22 * 0.07 = 0.0154
});

test('vat calculation with percentage header discount', function (): void {
    // Create order with header percentage discount
    $vatRate7 = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $vatRate19 = VatRate::factory()->create(['rate_percentage' => 0.19]);

    $order = Order::factory()
        ->has(OrderPosition::factory()
            ->for($vatRate19)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'total_base_net_price' => 100,
                'total_net_price' => 50, // 50% position discount
                'discount_percentage' => 0.5,
                'vat_rate_percentage' => 0.19,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->has(OrderPosition::factory()
            ->for($vatRate7)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'total_base_net_price' => 100,
                'total_net_price' => 100, // no position discount
                'vat_rate_percentage' => 0.07,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'language_id' => $this->defaultLanguage->id,
            'order_type_id' => $this->orderType->id,
            'currency_id' => Currency::factory()->create()->id,
            'contact_id' => $contact = Contact::factory()->create()->id,
            'address_invoice_id' => Address::factory()->create(['contact_id' => $contact])->id,
            'price_list_id' => PriceList::factory()->create()->id,
            'payment_type_id' => PaymentType::factory()->create()->id,
        ]);

    // Add 50% header discount
    $order->discounts()->create([
        'discount' => 0.5,
        'is_percentage' => true,
        'order_column' => 1,
    ]);

    $order->calculatePrices()->save();

    expect($order->total_net_price)->toEqual('75.00');

    // Check VAT calculations after header discount
    $vat19 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.1900000000');
    $vat7 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.0700000000');

    expect($vat19['total_net_price'])->toEqual('25.00');
    // 50 * 0.5
    expect($vat19['total_vat_price'])->toEqual('4.75');
    expect($vat7['total_net_price'])->toEqual('50.00');
    // 100 * 0.5
    expect($vat7['total_vat_price'])->toEqual('3.50');
});

test('vat calculation with position discounts', function (): void {
    // Create order with mixed VAT rates and position discounts
    $vatRate7 = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $vatRate19 = VatRate::factory()->create(['rate_percentage' => 0.19]);

    $order = Order::factory()
        ->has(OrderPosition::factory()
            ->for($vatRate19)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'total_base_net_price' => 100,
                'total_net_price' => 50, // 50% position discount
                'discount_percentage' => 0.5,
                'vat_rate_percentage' => 0.19,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->has(OrderPosition::factory()
            ->for($vatRate7)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'total_base_net_price' => 100,
                'total_net_price' => 100, // no position discount
                'vat_rate_percentage' => 0.07,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'language_id' => $this->defaultLanguage->id,
            'order_type_id' => $this->orderType->id,
            'currency_id' => Currency::factory()->create()->id,
            'contact_id' => $contact = Contact::factory()->create()->id,
            'address_invoice_id' => Address::factory()->create(['contact_id' => $contact])->id,
            'price_list_id' => PriceList::factory()->create()->id,
            'payment_type_id' => PaymentType::factory()->create()->id,
        ]);

    $order->calculatePrices()->save();

    expect($order->total_net_price)->toEqual('150.00');
    expect(count($order->total_vats))->toEqual(2);

    // Check individual VAT calculations
    $vat19 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.1900000000');
    $vat7 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.0700000000');

    expect($vat19['total_net_price'])->toEqual('50.00');
    expect($vat19['total_vat_price'])->toEqual('9.50');
    expect($vat7['total_net_price'])->toEqual('100.00');
    expect($vat7['total_vat_price'])->toEqual('7.00');
});

test('order discount with mixed vat rates and position discounts', function (): void {
    $vatRate19 = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $vatRate7 = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $vatRate0 = VatRate::factory()->create(['rate_percentage' => 0.00]);

    $order = Order::factory()
        ->has(OrderPosition::factory()
            ->for($vatRate19)
            ->state([
                'amount' => 1,
                'unit_net_price' => 2650,
                'unit_gross_price' => 3153.50,
                'total_base_net_price' => 2650,
                'total_base_gross_price' => 3153.50,
                'total_net_price' => 2385,
                'total_gross_price' => 2838.15,
                'discount_percentage' => 0.10,
                'vat_rate_percentage' => 0.19,
                'vat_price' => 453.15,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->has(OrderPosition::factory()
            ->for($vatRate7)
            ->state([
                'amount' => 2,
                'unit_net_price' => 100,
                'unit_gross_price' => 107,
                'total_base_net_price' => 200,
                'total_base_gross_price' => 214,
                'total_net_price' => 160,
                'total_gross_price' => 171.20,
                'discount_percentage' => 0.20,
                'vat_rate_percentage' => 0.07,
                'vat_price' => 11.20,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->has(OrderPosition::factory()
            ->for($vatRate0)
            ->state([
                'amount' => 1,
                'unit_net_price' => 500,
                'unit_gross_price' => 500,
                'total_base_net_price' => 500,
                'total_base_gross_price' => 500,
                'total_net_price' => 0,
                'total_gross_price' => 0,
                'discount_percentage' => 1.00,
                'vat_rate_percentage' => 0.00,
                'vat_price' => 0,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'language_id' => $this->defaultLanguage->id,
            'order_type_id' => $this->orderType->id,
            'currency_id' => Currency::factory()->create()->id,
            'contact_id' => $contact = Contact::factory()->create()->id,
            'address_invoice_id' => Address::factory()->create(['contact_id' => $contact])->id,
            'price_list_id' => PriceList::factory()->create()->id,
            'payment_type_id' => PaymentType::factory()->create()->id,
        ]);

    $order->discounts()->create([
        'discount' => 0.10,
        'is_percentage' => true,
        'order_column' => 1,
    ]);

    $order->calculatePrices()->save();

    expect($order->total_net_price)->toEqual('2290.50');

    $vat19 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.1900000000');
    $vat7 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.0700000000');
    $vat0 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.0000000000');

    expect($vat19['total_net_price'])->toEqual('2146.50');
    expect($vat19['total_vat_price'])->toEqual('407.84');

    expect($vat7['total_net_price'])->toEqual('144.00');
    expect($vat7['total_vat_price'])->toEqual('10.08');

    expect($vat0['total_net_price'])->toEqual('0.00');
    expect($vat0['total_vat_price'])->toEqual('0.00');

    expect($order->total_gross_price)->toEqual('2708.42');
});

test('vat calculation with repeating decimals', function (): void {
    // Test with 1/3 values that create repeating decimals
    $vatRate19 = VatRate::factory()->create(['rate_percentage' => 0.19]);

    $order = Order::factory()
        ->has(OrderPosition::factory()
            ->for($vatRate19)
            ->state([
                'amount' => 1,
                'unit_net_price' => 100,
                'total_base_net_price' => 100,
                'total_net_price' => 100,
                'vat_rate_percentage' => 0.19,
                'tenant_id' => $this->dbTenant->getKey(),
                'is_alternative' => false,
                'is_free_text' => false,
            ])
        )
        ->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'language_id' => $this->defaultLanguage->id,
            'order_type_id' => $this->orderType->id,
            'currency_id' => Currency::factory()->create()->id,
            'contact_id' => $contact = Contact::factory()->create()->id,
            'address_invoice_id' => Address::factory()->create(['contact_id' => $contact])->id,
            'price_list_id' => PriceList::factory()->create()->id,
            'payment_type_id' => PaymentType::factory()->create()->id,
        ]);

    // Add percentage discount that creates repeating decimal (1/3)
    $order->discounts()->create([
        'discount' => 0.333333333,  // 33.3333333%
        'is_percentage' => true,
        'order_column' => 1,
    ]);

    $order->calculatePrices()->save();

    // 100 * (1 - 0.333333) = 66.6667, but bcround should round to 66.67
    expect($order->total_net_price)->toEqual('66.67');

    $vat19 = collect($order->total_vats)->firstWhere('vat_rate_percentage', '0.1900000000');

    expect($vat19['total_net_price'])->toEqual('66.67');
    expect($vat19['total_vat_price'])->toEqual('12.67');
    // 66.67 * 0.19 = 12.6673
});

test('refresh invoice address updates address from address model', function (): void {
    // Update address in database
    $this->address->update([
        'company' => 'Updated Company Name',
        'street' => 'New Street 123',
        'city' => 'New City',
    ]);

    // Refresh invoice address
    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('refreshAddress', 'invoice')
        ->assertOk()
        ->assertHasNoErrors();

    // Verify address was updated on order with correct fields
    $refreshedOrder = $this->order->fresh();
    expect($refreshedOrder->address_invoice['company'])->toEqual('Updated Company Name');
    expect($refreshedOrder->address_invoice['street'])->toEqual('New Street 123');
    expect($refreshedOrder->address_invoice['city'])->toEqual('New City');
});

test('refresh delivery address updates address from address model', function (): void {
    // Update address in database
    $this->address->update([
        'company' => 'Updated Delivery Company',
        'street' => 'Delivery Street 456',
        'city' => 'Delivery City',
    ]);

    // Refresh delivery address
    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('refreshAddress', 'delivery')
        ->assertOk()
        ->assertHasNoErrors();

    // Verify address was updated on order with correct fields
    $refreshedOrder = $this->order->fresh();
    expect($refreshedOrder->address_delivery['company'])->toEqual('Updated Delivery Company');
    expect($refreshedOrder->address_delivery['street'])->toEqual('Delivery Street 456');
    expect($refreshedOrder->address_delivery['city'])->toEqual('Delivery City');
});

test('refresh invoice address switches to the contacts invoice address', function (): void {
    $newInvoiceAddress = Address::factory()->create([
        'contact_id' => $this->contact->id,
        'company' => 'New Invoice Company',
        'street' => 'Invoice Street 1',
        'city' => 'Invoice City',
        'is_invoice_address' => true,
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('refreshAddress', 'invoice')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('order.address_invoice_id', $newInvoiceAddress->id);

    $refreshedOrder = $this->order->fresh();
    expect($refreshedOrder->address_invoice_id)->toEqual($newInvoiceAddress->id);
    expect($refreshedOrder->address_invoice['company'])->toEqual('New Invoice Company');
    expect($refreshedOrder->address_invoice['street'])->toEqual('Invoice Street 1');
    expect($refreshedOrder->address_invoice['city'])->toEqual('Invoice City');
});

test('refresh delivery address switches to the contacts delivery address', function (): void {
    $newDeliveryAddress = Address::factory()->create([
        'contact_id' => $this->contact->id,
        'company' => 'New Delivery Company',
        'street' => 'Delivery Street 1',
        'city' => 'Delivery City',
        'is_delivery_address' => true,
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('refreshAddress', 'delivery')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('order.address_delivery_id', $newDeliveryAddress->id);

    $refreshedOrder = $this->order->fresh();
    expect($refreshedOrder->address_delivery_id)->toEqual($newDeliveryAddress->id);
    expect($refreshedOrder->address_delivery['company'])->toEqual('New Delivery Company');
    expect($refreshedOrder->address_delivery['street'])->toEqual('Delivery Street 1');
    expect($refreshedOrder->address_delivery['city'])->toEqual('Delivery City');
});

test('refresh invoice address on locked order fails', function (): void {
    $this->order->update(['is_locked' => true]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('refreshAddress', 'invoice')
        ->assertOk()
        ->assertHasErrors();
});

test('refresh delivery address on locked order fails', function (): void {
    $this->order->update(['is_locked' => true]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->call('refreshAddress', 'delivery')
        ->assertOk()
        ->assertHasErrors();
});

test('renders purchase subscription schedule parameters that do not fit the inputs of the other repeat methods', function (string $method, array $parameters): void {
    $purchaseSubscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::PurchaseSubscription,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $purchaseSubscriptionOrderType->id]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertViewIs('flux::livewire.order.purchase-subscription')
        ->set('schedule.cron.methods.basic', $method)
        ->set('schedule.cron.parameters.basic', $parameters)
        ->assertOk()
        ->assertSet('schedule.cron.parameters.basic', $parameters);
})->with([
    'a day of month above the highest hour' => ['monthlyOn', [31, '15:00', null]],
    'an hour where another method keeps a time' => ['twiceDaily', [1, 13, null]],
]);

test('switching the purchase subscription repeat method clears the parameters of the previous one', function (): void {
    $purchaseSubscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::PurchaseSubscription,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $purchaseSubscriptionOrderType->id]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('schedule.cron.methods.basic', 'monthlyOn')
        ->set('schedule.cron.parameters.basic', [28, '15:00', null])
        ->set('schedule.cron.methods.basic', 'dailyAt')
        ->assertOk()
        ->assertSet('schedule.cron.parameters.basic', [null, null, null])
        ->set('schedule.cron.methods.basic', 'weeklyOn')
        ->assertOk()
        ->assertSet('schedule.cron.parameters.basic', [1, '00:00']);
});

test('renders subscription schedule parameters that do not fit the inputs of the other repeat methods', function (string $method, array $parameters): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertViewIs('flux::livewire.order.subscription')
        ->set('schedule.cron.methods.basic', $method)
        ->set('schedule.cron.parameters.basic', $parameters)
        ->assertOk()
        ->assertSet('schedule.cron.parameters.basic', $parameters);
})->with([
    'a day of month where another method keeps a time' => ['monthlyOn', [31, '15:00', null]],
    'a time where another method keeps a day' => ['dailyAt', ['15:00', null, null]],
]);

test('switching the subscription repeat method applies the parameters of the new one', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('schedule.cron.methods.basic', 'monthlyOn')
        ->set('schedule.cron.parameters.basic', [28, '15:00', null])
        ->set('schedule.cron.methods.basic', 'dailyAt')
        ->assertOk()
        ->assertSet('schedule.cron.parameters.basic', [null, null, null]);
});

test('contract total prefill starts at the first run the scheduler will do', function (
    string $cronExpression,
    ?string $dueAt,
    int $cycles
): void {
    $this->travelTo('2026-12-01 01:00:00');

    $schedule = Schedule::create([
        'uuid' => Str::uuid(),
        'name' => 'ProcessSubscriptionOrder',
        'class' => ProcessSubscriptionOrder::class,
        'type' => RepeatableTypeEnum::Invokable,
        'cron' => [
            'methods' => ['basic' => 'monthlyOn', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => [1, '00:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'cron_expression' => $cronExpression,
        'due_at' => $dueAt,
        'ends_at' => '2027-03-01 00:01:00',
        'is_active' => true,
        'parameters' => ['orderId' => $this->order->getKey()],
    ]);
    $this->order->schedules()->attach($schedule->getKey());

    $gross = $this->order->refresh()->total_gross_price;

    Livewire::test(OrderView::class, ['id' => $this->order->getKey()])
        ->call('prefillContractTotal')
        ->assertSet('order.contract_total_amount', bcmul($cycles, $gross, 2));
})->with([
    'no due date' => ['0 0 1 * *', null, 3],
    'due date has passed' => ['0 0 1 * *', '2026-10-01 00:00:00', 3],
    'due date in the future' => ['0 0 1 * *', '2027-02-01 00:00:00', 2],
    'cron matches later on the due date' => ['0 6 1 * *', '2027-01-01 00:00:00', 2],
]);

test('contract total prefill counts every month end of a lastDayOfMonth schedule', function (): void {
    $this->travelTo('2026-11-04 01:00:00');

    $schedule = Schedule::create([
        'uuid' => Str::uuid(),
        'name' => 'ProcessSubscriptionOrder',
        'class' => ProcessSubscriptionOrder::class,
        'type' => RepeatableTypeEnum::Invokable,
        'cron' => [
            'methods' => ['basic' => 'lastDayOfMonth', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => ['06:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'cron_expression' => '0 6 30 * *',
        'due_at' => '2026-11-30 06:00:00',
        'ends_at' => '2027-03-01 00:00:00',
        'is_active' => true,
        'parameters' => ['orderId' => $this->order->getKey()],
    ]);
    $this->order->schedules()->attach($schedule->getKey());

    $gross = $this->order->refresh()->total_gross_price;

    Livewire::test(OrderView::class, ['id' => $this->order->getKey()])
        ->call('prefillContractTotal')
        ->assertSet('order.contract_total_amount', bcmul(4, $gross, 2));
});

test('the subscription time picker previews the schedule when it changes', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    $html = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set('schedule.cron.methods.basic', 'dailyAt')
        ->html();

    expect($html)
        ->not->toContain('<x-')
        ->and(Str::of($html)->after('tallstackui_formTime(')->before('<')->toString())
        ->toContain('previewSchedule');
});

test('contract total prefill does not count a run that falls exactly on the end of the schedule', function (
    string $dueAt,
    string $endsAt,
    int $cycles
): void {
    $this->travelTo('2026-12-01 01:00:00');

    $schedule = Schedule::create([
        'uuid' => Str::uuid(),
        'name' => 'ProcessSubscriptionOrder',
        'class' => ProcessSubscriptionOrder::class,
        'type' => RepeatableTypeEnum::Invokable,
        'cron' => [
            'methods' => ['basic' => 'monthlyOn', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => [1, '00:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'cron_expression' => '0 0 1 * *',
        'due_at' => $dueAt,
        'ends_at' => $endsAt,
        'is_active' => true,
        'parameters' => ['orderId' => $this->order->getKey()],
    ]);
    $this->order->schedules()->attach($schedule->getKey());

    $gross = $this->order->refresh()->total_gross_price;

    Livewire::test(OrderView::class, ['id' => $this->order->getKey()])
        ->call('prefillContractTotal')
        ->assertSet('order.contract_total_amount', bcmul($cycles, $gross, 2));
})->with([
    'due at equals end' => ['2027-01-01 00:00:00', '2027-01-01 00:00:00', 0],
    'later run equals end' => ['2027-01-01 00:00:00', '2027-04-01 00:00:00', 3],
    'end after the last run' => ['2027-01-01 00:00:00', '2027-04-01 00:01:00', 4],
]);

test('loading a schedule saved without newer parameters keeps their defaults', function (): void {
    $subscriptionOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Subscription,
    ]);

    $targetOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order->update(['order_type_id' => $subscriptionOrderType->id]);

    $scheduleId = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->set([
            'schedule.parameters.orderTypeId' => $targetOrderType->id,
            'schedule.parameters.orderId' => $this->order->id,
            'schedule.cron.methods.basic' => 'monthlyOn',
            'schedule.cron.parameters.basic' => ['1', '00:00', null],
        ])
        ->call('saveSchedule')
        ->assertReturned(true)
        ->get('schedule.id');

    Schedule::query()->whereKey($scheduleId)->update([
        'parameters' => json_encode([
            'orderId' => $this->order->id,
            'orderTypeId' => $targetOrderType->id,
        ]),
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertSet('schedule.id', $scheduleId)
        ->assertSet('schedule.parameters.orderTypeId', $targetOrderType->id)
        ->assertSet(
            'schedule.parameters',
            fn (array $parameters): bool => array_key_exists('minimumDurationValue', $parameters)
                && array_key_exists('minimumDurationUnit', $parameters)
                && array_key_exists('cancellationNoticeValue', $parameters)
                && array_key_exists('cancellationNoticeUnit', $parameters)
                && $parameters['autoPrint'] === false
                && $parameters['printLayouts'] === []
        )
        ->set([
            'schedule.parameters.minimumDurationValue' => 12,
            'schedule.parameters.minimumDurationUnit' => 'months',
        ])
        ->call('saveSchedule')
        ->assertReturned(true)
        ->assertHasNoErrors();

    expect(Schedule::query()->whereKey($scheduleId)->value('parameters'))
        ->minimumDurationValue->toBe(12)
        ->minimumDurationUnit->toBe('months')
        ->orderTypeId->toBe($targetOrderType->id);
});

test('documents modal hides the email column without the send mail permission', function (): void {
    $permission = FluxErp\Models\Permission::findOrCreate(
        'action.' . FluxErp\Actions\MailMessage\SendMail::name(),
        'web'
    );

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertDontSeeHtml('selectedPrintLayouts.email')
        ->assertSeeHtml('selectedPrintLayouts.download');

    $this->user->givePermissionTo($permission);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertSeeHtml('selectedPrintLayouts.email');
});

test('changing the invoice address of a purchase order takes the purchase payment type of the supplier', function (): void {
    $salesPaymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['is_sales' => true]);
    $purchasePaymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['is_purchase' => true]);
    $supplier = Contact::factory()->create([
        'payment_type_id' => $salesPaymentType->getKey(),
        'purchase_payment_type_id' => $purchasePaymentType->getKey(),
    ]);
    $supplierAddress = Address::factory()->create([
        'contact_id' => $supplier->getKey(),
    ]);

    $this->order->update([
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Purchase,
            'is_active' => true,
        ])->getKey(),
    ]);

    Livewire::test(OrderView::class, ['id' => $this->order->getKey()])
        ->set('order.address_invoice_id', $supplierAddress->getKey())
        ->assertOk()
        ->assertSet('order.payment_type_id', $purchasePaymentType->getKey());
});

test('saving an account number without bank code, country and bic fails', function (): void {
    Livewire::test(OrderView::class, ['id' => $this->order->getKey()])
        ->set('order.account_number', '123456789')
        ->call('save')
        ->assertReturned(false)
        ->assertHasErrors(['order.bank_code', 'order.bank_country_id', 'order.bic']);

    expect($this->order->refresh()->account_number)->toBeNull();
});

test('replicate order types are limited to the tenant of the order', function (): void {
    $otherTenant = Tenant::factory()->create();

    OrderType::factory()
        ->count(10)
        ->hasAttached(factory: $otherTenant, relationship: 'tenants')
        ->create(['is_active' => true, 'is_hidden' => false]);

    $refund = OrderType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create([
            'order_type_enum' => OrderTypeEnum::Refund,
            'is_active' => true,
            'is_hidden' => false,
        ]);

    $hidden = OrderType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['is_active' => true, 'is_hidden' => true]);

    Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertViewHas(
            'orderTypes',
            function (array $orderTypes) use ($refund, $hidden, $otherTenant): bool {
                $ids = array_column($orderTypes, 'id');

                return in_array($refund->getKey(), $ids)
                    && ! in_array($hidden->getKey(), $ids)
                    && OrderType::query()
                        ->whereKey($ids)
                        ->whereRelation('tenants', 'tenant_id', $otherTenant->getKey())
                        ->doesntExist();
            }
        );
});

test('even out balance books against a virtual bank connection without ledger account', function (): void {
    $cashRegister = BankConnection::factory()->create([
        'ledger_account_id' => LedgerAccount::factory()
            ->create(['tenant_id' => $this->dbTenant->getKey()])
            ->getKey(),
        'is_active' => true,
        'is_virtual' => true,
    ]);
    $clearing = BankConnection::factory()->create([
        'ledger_account_id' => null,
        'is_active' => true,
        'is_virtual' => true,
    ]);

    $this->order->update(['invoice_number' => Str::uuid()->toString(), 'balance' => 119]);

    $creditNote = Order::factory()->create([
        'parent_id' => $this->order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'payment_type_id' => $this->order->payment_type_id,
        'price_list_id' => $this->order->price_list_id,
        'currency_id' => $this->order->currency_id,
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'address_delivery_id' => $this->address->getKey(),
        'total_gross_price' => -119,
        'balance' => -119,
    ]);

    Livewire::test(OrderView::class, ['id' => $creditNote->getKey()])
        ->call('evenOutBalance')
        ->assertOk();

    expect(Transaction::query()->where('bank_connection_id', $clearing->getKey())->count())->toBe(2)
        ->and(Transaction::query()->where('bank_connection_id', $cashRegister->getKey())->exists())->toBeFalse();
});

test('even out balance books never against a cash book', function (): void {
    $cashBook = BankConnection::factory()->create([
        'ledger_account_id' => null,
        'is_active' => true,
        'is_cash_book' => true,
        'is_virtual' => true,
    ]);
    $clearing = BankConnection::factory()->create([
        'ledger_account_id' => null,
        'is_active' => true,
        'is_virtual' => true,
    ]);

    $this->order->update(['invoice_number' => Str::uuid()->toString(), 'balance' => 119]);

    $creditNote = Order::factory()->create([
        'parent_id' => $this->order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'payment_type_id' => $this->order->payment_type_id,
        'price_list_id' => $this->order->price_list_id,
        'currency_id' => $this->order->currency_id,
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'address_delivery_id' => $this->address->getKey(),
        'total_gross_price' => -119,
        'balance' => -119,
    ]);

    Livewire::test(OrderView::class, ['id' => $creditNote->getKey()])
        ->call('evenOutBalance')
        ->assertOk();

    expect(Transaction::query()->where('bank_connection_id', $clearing->getKey())->count())->toBe(2)
        ->and(Transaction::query()->where('bank_connection_id', $cashBook->getKey())->exists())->toBeFalse();
});

test('even out balance offsets a credit note only once', function (): void {
    BankConnection::factory()->create([
        'ledger_account_id' => null,
        'is_active' => true,
        'is_virtual' => true,
    ]);

    $this->order->update(['invoice_number' => Str::uuid()->toString(), 'balance' => 119]);

    $creditNote = Order::factory()->create([
        'parent_id' => $this->order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'payment_type_id' => $this->order->payment_type_id,
        'price_list_id' => $this->order->price_list_id,
        'currency_id' => $this->order->currency_id,
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'address_delivery_id' => $this->address->getKey(),
        'total_gross_price' => -50,
        'balance' => -50,
    ]);

    Livewire::test(OrderView::class, ['id' => $creditNote->getKey()])
        ->call('evenOutBalance')
        ->assertOk()
        ->call('evenOutBalance')
        ->assertOk();

    expect(Transaction::query()->count())->toBe(2)
        ->and($this->order->refresh()->balance)->toEqual(bcsub($this->order->total_gross_price, 50, 2))
        ->and($creditNote->refresh()->balance)->toEqual(0);
});

test('order view binds address lines and discount names as text', function (): void {
    $html = Livewire::test(OrderView::class, ['id' => $this->order->id])
        ->assertOk()
        ->html();

    expect($html)
        ->not->toContain("join('<br>')")
        ->not->toMatch('/x-html="\s*discount\.name\s*"/')
        ->toMatch('/x-text="\s*discount\.name\s*"/');
});
