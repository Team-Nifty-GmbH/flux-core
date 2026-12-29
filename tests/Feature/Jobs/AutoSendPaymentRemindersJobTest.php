<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Events\Order\PaymentReminderNotMailableEvent;
use FluxErp\Jobs\Accounting\AutoSendPaymentRemindersJob;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\EmailTemplate;
use FluxErp\Models\Language;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentReminder;
use FluxErp\Models\PaymentReminderText;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\User;
use FluxErp\Notifications\Order\PaymentReminderNotMailableNotification;
use FluxErp\Settings\AccountingSettings;
use FluxErp\States\Order\PaymentState\Paid;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Mail::fake();

    // Reminders are dispatched as a queued batch; run them synchronously here.
    config(['queue.default' => 'sync']);

    AccountingSettings::fake([
        'auto_send_reminders' => true,
        'auto_accept_secure_transaction_matches' => false,
    ]);

    $this->contact = Contact::factory()
        ->create();

    $this->address = Address::factory()
        ->state([
            'contact_id' => $this->contact->id,
            'email_primary' => 'test@example.com',
        ])
        ->for($this->contact, 'contact')
        ->create();

    $this->contact->update([
        'main_address_id' => $this->address->id,
    ]);

    $this->orderType = OrderType::factory()
        ->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ]);

    $emailTemplate = EmailTemplate::factory()->create();
    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => $emailTemplate->getKey(),
    ]);
});

test('sends payment reminders for overdue orders', function (): void {
    $overdueOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
            'payment_reminder_days_1' => 14,
            'payment_reminder_days_2' => 14,
            'payment_reminder_days_3' => 14,
        ])
        ->create();

    // Force balance update after creation (it gets reset by observers)
    $overdueOrder->update(['balance' => 100.00]);

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $overdueOrder->id)->exists())->toBeTrue();
});

test('sends the next level for orders that were already reminded', function (): void {
    PaymentReminderText::factory()->create([
        'reminder_level' => 2,
        'email_template_id' => EmailTemplate::factory()->create()->getKey(),
    ]);
    $overdueOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 1,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
            'payment_reminder_days_1' => 14,
            'payment_reminder_days_2' => 14,
            'payment_reminder_days_3' => 14,
        ])
        ->create();

    // Force balance update after creation (it gets reset by observers)
    $overdueOrder->update(['balance' => 100.00]);

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $overdueOrder->id)->pluck('reminder_level')->all())->toBe([2]);
});

test('does not send payment reminders when setting is disabled', function (): void {
    AccountingSettings::fake([
        'auto_send_reminders' => false,
        'auto_accept_secure_transaction_matches' => false,
    ]);

    $overdueOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
        ])
        ->create();

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $overdueOrder->id)->exists())->toBeFalse();
});

test('does not send payment reminders for orders without invoice number', function (): void {
    $orderWithoutInvoiceNumber = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => null,
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
        ])
        ->create();

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $orderWithoutInvoiceNumber->id)->exists())->toBeFalse();
});

test('does not send payment reminders for orders with zero balance', function (): void {
    $paidOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 0,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
        ])
        ->create();

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $paidOrder->id)->exists())->toBeFalse();
});

test('does not send payment reminders for paid orders', function (): void {
    $paidOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
        ])
        ->create();

    // Paid order with stale open balance must not be reminded
    $paidOrder->update([
        'balance' => 100.00,
        'payment_state' => Paid::class,
    ]);

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $paidOrder->id)->exists())->toBeFalse();
});

test('does not send payment reminders for overpaid orders', function (): void {
    $overpaidOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => -100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
        ])
        ->create();

    $overpaidOrder->update(['balance' => -100.00]);

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $overpaidOrder->id)->exists())->toBeFalse();
});

test('does not send payment reminders for not yet due orders', function (): void {
    $notYetDueOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->addDay()->toDateString(),
        ])
        ->create();

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $notYetDueOrder->id)->exists())->toBeFalse();
});

test('does not send payment reminders for purchase orders', function (): void {
    $purchaseOrderType = OrderType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create([
            'order_type_enum' => OrderTypeEnum::Purchase,
            'is_active' => true,
        ]);

    $purchaseOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($purchaseOrderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
        ])
        ->create();

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $purchaseOrder->id)->exists())->toBeFalse();
});

test('does not send payment reminders for orders at maximum reminder level', function (): void {
    $maxLevelOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 3,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
        ])
        ->create();

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $maxLevelOrder->id)->exists())->toBeFalse();
});

test('falls back to contact invoice address when order address has no email', function (): void {
    $addressWithoutEmail = Address::factory()
        ->state([
            'contact_id' => $this->contact->id,
            'email_primary' => null,
            'is_main_address' => false,
            'is_invoice_address' => false,
            'is_delivery_address' => false,
        ])
        ->for($this->contact, 'contact')
        ->create();

    $contactInvoiceAddress = Address::factory()
        ->state([
            'contact_id' => $this->contact->id,
            'email_primary' => 'invoice@example.com',
            'is_main_address' => false,
            'is_invoice_address' => false,
            'is_delivery_address' => false,
        ])
        ->for($this->contact, 'contact')
        ->create();

    $this->contact->update([
        'invoice_address_id' => $contactInvoiceAddress->id,
    ]);

    $order = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $addressWithoutEmail->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
            'payment_reminder_days_1' => 14,
            'payment_reminder_days_2' => 14,
            'payment_reminder_days_3' => 14,
        ])
        ->create();

    $order->update(['balance' => 100.00]);

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $order->id)->exists())->toBeTrue();
});

test('falls back to contact main address when no invoice addresses have email', function (): void {
    $addressWithoutEmail = Address::factory()
        ->state([
            'contact_id' => $this->contact->id,
            'email_primary' => null,
            'is_main_address' => false,
            'is_invoice_address' => false,
            'is_delivery_address' => false,
        ])
        ->for($this->contact, 'contact')
        ->create();

    $order = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $addressWithoutEmail->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
            'payment_reminder_days_1' => 14,
            'payment_reminder_days_2' => 14,
            'payment_reminder_days_3' => 14,
        ])
        ->create();

    $order->update(['balance' => 100.00]);

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $order->id)->exists())->toBeTrue();
});

test('does not send payment reminders when no address has email', function (): void {
    $addressWithoutEmail = Address::factory()
        ->state([
            'contact_id' => $this->contact->id,
            'email_primary' => null,
            'is_main_address' => false,
            'is_invoice_address' => false,
            'is_delivery_address' => false,
        ])
        ->for($this->contact, 'contact')
        ->create();

    $this->contact->update([
        'main_address_id' => $addressWithoutEmail->id,
    ]);

    $this->address->update(['email_primary' => null]);

    $order = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $addressWithoutEmail->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
        ])
        ->create();

    $job = new AutoSendPaymentRemindersJob();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $order->id)->exists())->toBeFalse();
});

test('resolveMailableInvoiceAddress prefers order invoice address', function (): void {
    $order = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
        ])
        ->create();

    $order->load(['addressInvoice', 'contact.mainAddress', 'contact.invoiceAddress']);

    expect($order->resolveMailableInvoiceAddress()->getKey())->toBe($this->address->getKey());
});

test('resolveMailableInvoiceAddress falls back to contact invoice address', function (): void {
    $addressWithoutEmail = Address::factory()
        ->state([
            'contact_id' => $this->contact->id,
            'email_primary' => null,
            'is_main_address' => false,
            'is_invoice_address' => false,
            'is_delivery_address' => false,
        ])
        ->for($this->contact, 'contact')
        ->create();

    $contactInvoiceAddress = Address::factory()
        ->state([
            'contact_id' => $this->contact->id,
            'email_primary' => 'invoice@example.com',
            'is_main_address' => false,
            'is_invoice_address' => false,
            'is_delivery_address' => false,
        ])
        ->for($this->contact, 'contact')
        ->create();

    $this->contact->update([
        'invoice_address_id' => $contactInvoiceAddress->id,
    ]);

    $order = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $addressWithoutEmail->id,
        ])
        ->create();

    $order->load(['addressInvoice', 'contact.mainAddress', 'contact.invoiceAddress']);

    expect($order->resolveMailableInvoiceAddress()->getKey())->toBe($contactInvoiceAddress->getKey());
});

test('resolveMailableInvoiceAddress falls back to contact main address', function (): void {
    $addressWithoutEmail = Address::factory()
        ->state([
            'contact_id' => $this->contact->id,
            'email_primary' => null,
            'is_main_address' => false,
            'is_invoice_address' => false,
            'is_delivery_address' => false,
        ])
        ->for($this->contact, 'contact')
        ->create();

    $order = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $addressWithoutEmail->id,
        ])
        ->create();

    $order->load(['addressInvoice', 'contact.mainAddress', 'contact.invoiceAddress']);

    expect($order->resolveMailableInvoiceAddress()->getKey())->toBe($this->address->getKey());
});

test('processes only specified order ids when provided', function (): void {
    $order1 = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
            'payment_reminder_days_1' => 14,
            'payment_reminder_days_2' => 14,
            'payment_reminder_days_3' => 14,
        ])
        ->create();

    $order2 = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
            'payment_reminder_days_1' => 14,
            'payment_reminder_days_2' => 14,
            'payment_reminder_days_3' => 14,
        ])
        ->create();

    // Force balance update after creation (it gets reset by observers)
    $order1->update(['balance' => 100.00]);
    $order2->update(['balance' => 100.00]);

    $job = new AutoSendPaymentRemindersJob([$order1->id]);
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $order1->id)->exists())->toBeTrue();
    expect(PaymentReminder::query()->where('order_id', $order2->id)->exists())->toBeFalse();
});

test('notifies the agent and responsible user when a due invoice has no email address', function (): void {
    Notification::fake();

    $agent = User::factory()->create(['is_active' => true]);
    $responsibleUser = User::factory()->create(['is_active' => true]);
    $this->address->update(['email_primary' => null]);

    $order = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'agent_id' => $agent->getKey(),
            'responsible_user_id' => $responsibleUser->getKey(),
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
        ])
        ->create();

    $order->update(['balance' => 100.00]);

    (new AutoSendPaymentRemindersJob())->handle();

    expect(PaymentReminder::query()->where('order_id', $order->id)->exists())->toBeFalse();

    foreach ([$agent, $responsibleUser] as $user) {
        Notification::assertSentTo(
            $user,
            PaymentReminderNotMailableNotification::class,
            fn (PaymentReminderNotMailableNotification $notification): bool => $notification->event->order->is($order)
        );
    }
});

test('dispatches no not mailable event for invoices that can be mailed or are not due', function (): void {
    Event::fake([PaymentReminderNotMailableEvent::class]);

    Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $this->contact->id,
            'address_invoice_id' => $this->address->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
            'payment_reminder_days_1' => 14,
        ])
        ->create()
        ->update(['balance' => 100.00]);

    $contactWithoutEmail = Contact::factory()->create();
    $addressWithoutEmail = Address::factory()
        ->for($contactWithoutEmail, 'contact')
        ->create(['email_primary' => null]);
    $contactWithoutEmail->update(['main_address_id' => $addressWithoutEmail->id]);

    Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory()->state(['is_direct_debit' => false]), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $contactWithoutEmail->id,
            'address_invoice_id' => $addressWithoutEmail->id,
            'invoice_number' => Str::uuid(),
            'is_locked' => true,
            'balance' => 100.00,
            'payment_reminder_current_level' => 0,
            'payment_reminder_next_date' => now()->addDay()->toDateString(),
        ])
        ->create()
        ->update(['balance' => 100.00]);

    (new AutoSendPaymentRemindersJob())->handle();

    Event::assertNotDispatched(PaymentReminderNotMailableEvent::class);
});
