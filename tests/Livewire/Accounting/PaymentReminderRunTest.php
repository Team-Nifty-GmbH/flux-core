<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Jobs\Accounting\SendPaymentReminderJob;
use FluxErp\Livewire\Accounting\PaymentReminderRun;
use FluxErp\Livewire\EditMail;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\EmailTemplate;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentReminder;
use FluxErp\Models\PaymentReminderText;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

function createDueReminderOrders(int $count, ?Contact $contact = null, array $attributes = []): Collection
{
    $shared = [
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached(test()->dbTenant, relationship: 'tenants')
            ->create(['is_direct_debit' => false])
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => test()->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => test()->defaultLanguage->getKey(),
        'is_locked' => true,
        'payment_reminder_current_level' => 0,
    ];

    return collect(range(1, $count))->map(function (int $index) use ($contact, $attributes, $shared): Order {
        $orderContact = $contact ?? Contact::factory()->create();
        $addressId = data_get($attributes, 'address_invoice_id') ?? Address::factory()->create([
            'contact_id' => $orderContact->getKey(),
            'email_primary' => 'customer-' . $orderContact->getKey() . '@example.com',
            'is_main_address' => true,
            'is_invoice_address' => true,
        ])->getKey();

        $order = Order::factory()->create(array_merge($shared, [
            'contact_id' => $orderContact->getKey(),
            'address_invoice_id' => $addressId,
            'invoice_number' => 'INV-' . Str::uuid(),
        ], $attributes));

        Order::query()->whereKey($order->getKey())->update([
            'balance' => 100,
            'payment_state' => 'open',
            'payment_reminder_next_date' => now()->subDays(100 - $index)->toDateString(),
        ]);

        return $order;
    });
}

function reminderGroupKey(Order $order): string
{
    return $order->contact_id . '-1-' . $order->address_invoice_id;
}

function configureReminderMail(): void
{
    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => EmailTemplate::factory()->create()->getKey(),
    ]);
}

test('payment reminder run renders', function (): void {
    Livewire::test(PaymentReminderRun::class)
        ->assertOk();
});

test('payment reminder run lists due orders and preselects them', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create([
            'is_direct_debit' => false,
        ]);

    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => true,
        'invoice_number' => 'INV-2026-200',
        'payment_reminder_current_level' => 0,
    ]);

    Order::query()->whereKey($order->getKey())->update([
        'balance' => 250,
        'payment_state' => 'open',
        'payment_reminder_next_date' => now()->subDays(5)->toDateString(),
    ]);

    $component = Livewire::test(PaymentReminderRun::class);

    // Both send buttons ask before sending, and the question sits on the element that carries wire:click.
    $confirmButtons = Str::of($component->html())
        ->explode('<button')
        ->map(fn (string $button) => Str::before($button, '</button>'))
        ->filter(fn (string $button) => str_contains($button, 'wire:flux-confirm'));

    expect($confirmButtons)->toHaveCount(2)
        ->each->toContain('wire:click="send', 'confirmedOrderIds)"');

    $component
        ->assertSet('groups', fn (array $groups) => count($groups) === 1)
        ->assertSet('selectedOrders', fn (array $ids) => in_array((string) $order->getKey(), $ids, true))
        // A non-matching level filter yields no groups.
        ->set('filterLevel', '3')
        ->assertSet('groups', []);
});

test('only the page itself is paginated', function (): void {
    createDueReminderOrders(51);

    Livewire::test(PaymentReminderRun::class)
        ->assertCount('groups', 50);

    $paymentReminderRun = app(PaymentReminderRun::class);
    $paymentReminderRun->loadData();

    expect($paymentReminderRun->groups)->toHaveCount(51);
});

test('searches due orders by the contact name', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_main_address' => true,
        'is_invoice_address' => true,
        'company' => 'Wunderlich Verlag GmbH',
    ]);
    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create([
            'is_direct_debit' => false,
        ]);

    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => true,
        'invoice_number' => 'INV-2026-201',
        'payment_reminder_current_level' => 0,
    ]);

    Order::query()->whereKey($order->getKey())->update([
        'balance' => 250,
        'payment_state' => 'open',
        'payment_reminder_next_date' => now()->subDays(5)->toDateString(),
    ]);

    Livewire::test(PaymentReminderRun::class)
        ->set('search', 'Wunderlich')
        ->assertSet('groups', fn (array $groups) => count($groups) === 1)
        ->set('search', 'no such company')
        ->assertSet('groups', []);
});

test('sent orders disappear from the list without a manual reload', function (): void {
    Queue::fake();

    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create([
            'is_direct_debit' => false,
        ]);

    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => true,
        'invoice_number' => 'INV-2026-201',
        'payment_reminder_current_level' => 0,
    ]);

    Order::query()->whereKey($order->getKey())->update([
        'balance' => 250,
        'payment_state' => 'open',
        'payment_reminder_next_date' => now()->subDays(5)->toDateString(),
    ]);

    // Only a reminder level with a mail template can actually be sent, and only
    // sent orders may disappear from the list.
    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => EmailTemplate::factory()->create()->getKey(),
    ]);

    // The sends run as a queued batch; the database has not changed yet when the
    // component reloads, so the sent orders must be hidden optimistically.
    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->assertSet('groups', fn (array $groups) => count($groups) === 1)
        ->call('sendSelected')
        ->assertSet('groups', fn (array $groups) => $groups === [])
        ->assertSet('selectedOrders', []);
});

test('a single invoice can be edited as a mail before it is sent', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create([
            'is_direct_debit' => false,
        ]);

    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => true,
        'invoice_number' => 'INV-2026-203',
        'payment_reminder_current_level' => 0,
    ]);

    Order::query()->whereKey($order->getKey())->update([
        'balance' => 250,
        'payment_state' => 'open',
        'payment_reminder_next_date' => now()->subDays(5)->toDateString(),
    ]);

    $emailTemplate = EmailTemplate::factory()->create();
    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => $emailTemplate->getKey(),
    ]);

    // The mail dialog is the whole point: the user edits the text before sending,
    // which only works for a single invoice, never for the bulk run.
    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->call('editMail', $order->getKey())
        ->assertSet('documentOrderId', $order->getKey())
        ->set('selectedPrintLayouts.email', ['payment-reminder'])
        ->call('createDocuments')
        ->assertHasNoErrors()
        ->assertDispatched('createFromSession');

    expect(PaymentReminder::query()->where('order_id', $order->getKey())->count())->toBe(1)
        ->and(PaymentReminder::query()->where('order_id', $order->getKey())->value('reminder_level'))
        ->toBe(1);
});

test('the reminder mail defaults to the template of the reminder level', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create([
            'is_direct_debit' => false,
        ]);

    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => true,
        'invoice_number' => 'INV-2026-204',
        'payment_reminder_current_level' => 0,
    ]);

    Order::query()->whereKey($order->getKey())->update([
        'balance' => 250,
        'payment_state' => 'open',
        'payment_reminder_next_date' => now()->subDays(5)->toDateString(),
    ]);

    $emailTemplate = EmailTemplate::factory()->create();
    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => $emailTemplate->getKey(),
    ]);

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->call('editMail', $order->getKey())
        ->set('selectedPrintLayouts.email', ['payment-reminder'])
        ->call('createDocuments')
        ->assertDispatched('createFromSession', function (string $event, array $params) use ($emailTemplate): bool {
            $messages = session()->get($params['key']);

            return count($messages) === 1
                && $messages[0]['default_template_id'] === $emailTemplate->getKey()
                && $messages[0]['to'] === ['reminder@example.com'];
        });
});

test('the mail dialog shows the rendered reminder text instead of the placeholders', function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create([
            'is_direct_debit' => false,
        ]);

    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => true,
        'invoice_number' => 'INV-2026-205',
        'payment_reminder_current_level' => 0,
    ]);

    Order::query()->whereKey($order->getKey())->update([
        'balance' => 250,
        'payment_state' => 'open',
        'payment_reminder_next_date' => now()->subDays(5)->toDateString(),
    ]);

    // Mirrors how the editor stores a variable in a real reminder template.
    $emailTemplate = EmailTemplate::factory()->create([
        'html_body' => '<p>Rechnung <span data-type="blade-variable" '
            . 'data-value="$paymentReminder-&gt;order-&gt;invoice_number">Rechnungsnummer</span></p>',
    ]);
    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => $emailTemplate->getKey(),
    ]);

    $sessionKey = null;

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->call('editMail', $order->getKey())
        ->set('selectedPrintLayouts.email', ['payment-reminder'])
        ->call('createDocuments')
        ->assertDispatched('createFromSession', function (string $event, array $params) use (&$sessionKey): bool {
            $sessionKey = $params['key'];

            return true;
        });

    // The user has to see the finished text, not the raw placeholder markup.
    Livewire::actingAs($this->user)
        ->test(EditMail::class)
        ->call('createFromSession', $sessionKey)
        ->assertSet('mailMessage.html_body', fn (?string $body): bool => str_contains($body ?? '', 'INV-2026-205')
            && ! str_contains($body ?? '', 'blade-variable')
        );
});

test('orders that cannot be sent stay in the list instead of looking sent', function (): void {
    Queue::fake();

    $contact = Contact::factory()->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_main_address' => true,
        'is_invoice_address' => true,
    ]);
    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
    $paymentType = PaymentType::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create([
            'is_direct_debit' => false,
        ]);

    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => true,
        'invoice_number' => 'INV-2026-202',
        'payment_reminder_current_level' => 0,
    ]);

    Order::query()->whereKey($order->getKey())->update([
        'balance' => 250,
        'payment_state' => 'open',
        'payment_reminder_next_date' => now()->subDays(5)->toDateString(),
    ]);

    // The reminder level has a text but no email template, so nothing can be mailed.
    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => null,
    ]);

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->assertSet('groups', fn (array $groups) => count($groups) === 1)
        ->call('sendSelected')
        ->assertSet('groups', fn (array $groups) => count($groups) === 1)
        ->assertSet('sentOrderIds', [])
        ->assertDispatched('ts-ui:toast', type: 'warning', persistent: true);

    Queue::assertNotPushed(SendPaymentReminderJob::class);
});

test('payment reminder run sizes the level filter on a wrapper element', function (): void {
    // TallStackUI does not pass `class` to the outer element of the select
    Livewire::test(PaymentReminderRun::class)
        ->assertSeeHtmlInOrder(['<div class="w-44">', 'filterLevel']);
});

test('the number of queries does not grow with the number of due contacts', function (): void {
    $countQueries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(PaymentReminderRun::class);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    // Half of the invoices have no own email, so their contact's invoice address is resolved.
    $createOrders = fn (int $count): Collection => createDueReminderOrders($count)
        ->nth(2)
        ->each(function (Order $order): void {
            Contact::query()->whereKey($order->contact_id)->first()->update([
                'invoice_address_id' => Address::factory()->create([
                    'contact_id' => $order->contact_id,
                    'email_primary' => 'invoice-' . $order->contact_id . '@example.com',
                ])->getKey(),
            ]);
            Address::query()->whereKey($order->address_invoice_id)->update(['email_primary' => null]);
        });

    $createOrders(2);
    $countQueries();
    $queriesForTwo = $countQueries();

    $createOrders(6);

    expect($countQueries())->toBe($queriesForTwo);

    Livewire::test(PaymentReminderRun::class)
        ->assertCount('groups', 8)
        ->assertSet('groups', fn (array $groups): bool => collect($groups)
            ->filter(fn (array $group): bool => str_starts_with($group['recipient_email'], 'invoice-'))
            ->count() === 4);
});

test('every reminder goes to the address of its own invoice', function (): void {
    Queue::fake();
    configureReminderMail();

    $address = fn (Contact $contact, ?string $email, array $attributes = []): Address => Address::factory()->create(
        array_merge([
            'contact_id' => $contact->getKey(),
            'email_primary' => $email,
            'is_main_address' => false,
            'is_invoice_address' => false,
        ], $attributes)
    );

    $withReminderAddress = Contact::factory()->create();
    $address($withReminderAddress, 'reminder@example.com', ['is_payment_reminder_address' => true]);
    $reminderOrder = createDueReminderOrders(1, $withReminderAddress, [
        'address_invoice_id' => $address($withReminderAddress, 'ignored@example.com')->getKey(),
    ])->first();

    $withInvoiceAddress = Contact::factory()->create();
    $withInvoiceAddress->update([
        'main_address_id' => $address($withInvoiceAddress, 'main@example.com')->getKey(),
        'invoice_address_id' => $address($withInvoiceAddress, 'invoice@example.com')->getKey(),
    ]);
    $withoutEmail = $address($withInvoiceAddress, null)->getKey();
    $contactOrder = createDueReminderOrders(1, $withInvoiceAddress, ['address_invoice_id' => $withoutEmail])
        ->first();

    $ownAddressOrder = createDueReminderOrders(1, $withInvoiceAddress, [
        'address_invoice_id' => $address($withInvoiceAddress, 'order@example.com')->getKey(),
    ])->first();

    $withSeveralAddresses = Contact::factory()->create();
    $severalAddressesOrders = collect(['first@example.com', 'second@example.com'])
        ->map(fn (string $email): Order => createDueReminderOrders(1, $withSeveralAddresses, [
            'address_invoice_id' => $address($withSeveralAddresses, $email)->getKey(),
        ])->first());

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->call('sendSelected');

    $recipients = Queue::pushed(SendPaymentReminderJob::class)
        ->mapWithKeys(fn (SendPaymentReminderJob $job): array => [
            $job->orderId => $job->recipientOverride ?: Order::query()
                ->whereKey($job->orderId)
                ->first()
                ->resolveMailablePaymentReminderAddress()
                ->email_primary,
        ])
        ->all();

    expect($recipients)->toHaveCount(5)
        ->and(data_get($recipients, $reminderOrder->getKey()))->toBe('reminder@example.com')
        ->and(data_get($recipients, $contactOrder->getKey()))->toBe('invoice@example.com')
        ->and(data_get($recipients, $ownAddressOrder->getKey()))->toBe('order@example.com')
        ->and(data_get($recipients, $severalAddressesOrders[0]->getKey()))->toBe('first@example.com')
        ->and(data_get($recipients, $severalAddressesOrders[1]->getKey()))->toBe('second@example.com');
});

test('groups the invoices of a contact by the address the reminder goes to', function (): void {
    $contact = Contact::factory()->create();
    [$first, $second] = Address::factory()->count(2)->sequence(
        ['email_primary' => 'first@example.com'],
        ['email_primary' => 'second@example.com']
    )->create(['contact_id' => $contact->getKey()])->all();
    $contact->update(['invoice_address_id' => $first->getKey(), 'main_address_id' => $second->getKey()]);
    $withoutEmail = Address::factory()->create(['contact_id' => $contact->getKey(), 'email_primary' => null]);

    $firstOrders = createDueReminderOrders(2, $contact, ['address_invoice_id' => $first->getKey()]);
    $secondOrder = createDueReminderOrders(1, $contact, ['address_invoice_id' => $second->getKey()])->first();
    // Without an own email the reminder goes to the invoice address of the contact.
    $fallbackOrder = createDueReminderOrders(1, $contact, ['address_invoice_id' => $withoutEmail->getKey()])->first();

    $groups = fn (): array => collect(Livewire::test(PaymentReminderRun::class)->get('groups'))
        ->mapWithKeys(fn (array $group): array => [
            $group['recipient_email'] => collect($group['orders'])->pluck('id')->sort()->values()->all(),
        ])
        ->all();

    expect($groups())->toEqual([
        'first@example.com' => $firstOrders
            ->push($fallbackOrder)
            ->map(fn (Order $order): int => $order->getKey())
            ->all(),
        'second@example.com' => [$secondOrder->getKey()],
    ]);

    // A maintained payment reminder address applies to every invoice of the contact.
    Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'reminder@example.com',
        'is_payment_reminder_address' => true,
    ]);

    // Collapsed rows of the same contact only differ by the recipient.
    Livewire::test(PaymentReminderRun::class)->assertSee('Recipient: reminder@example.com');

    expect(array_keys($groups()))->toBe(['reminder@example.com'])
        ->and($groups()['reminder@example.com'])->toHaveCount(4);
});

test('an edited recipient only applies to the invoices of its own address', function (): void {
    Queue::fake();
    configureReminderMail();
    $contact = Contact::factory()->create();
    [$editedOrder, $otherOrder] = collect(['first@example.com', 'second@example.com'])
        ->map(fn (string $email): Order => createDueReminderOrders(1, $contact, [
            'address_invoice_id' => Address::factory()
                ->create(['contact_id' => $contact->getKey(), 'email_primary' => $email])
                ->getKey(),
        ])->first())
        ->all();

    $component = Livewire::actingAs($this->user)->test(PaymentReminderRun::class);
    $editedKey = collect($component->get('groups'))->firstWhere('recipient_email', 'first@example.com')['key'];

    $component
        ->set('recipientEmails.' . $editedKey, 'edited@example.com')
        ->call('sendSelected');

    expect(Queue::pushed(SendPaymentReminderJob::class)->pluck('recipientOverride', 'orderId')->all())
        ->toEqual([
            $editedOrder->getKey() => 'edited@example.com',
            $otherOrder->getKey() => 'second@example.com',
        ]);
});

test('the mail dialog uses the recipient of the group the invoice is listed in', function (?string $edited): void {
    configureReminderMail();
    $contact = Contact::factory()->create();
    $orders = collect(['first@example.com', 'second@example.com'])
        ->map(fn (string $email): Order => createDueReminderOrders(1, $contact, [
            'address_invoice_id' => Address::factory()
                ->create(['contact_id' => $contact->getKey(), 'email_primary' => $email])
                ->getKey(),
        ])->first());

    $component = Livewire::actingAs($this->user)->test(PaymentReminderRun::class);
    $secondKey = collect($component->get('groups'))->firstWhere('recipient_email', 'second@example.com')['key'];

    if ($edited) {
        $component->set('recipientEmails.' . $secondKey, $edited);
    }

    $component
        ->call('editMail', $orders[1]->getKey())
        ->set('selectedPrintLayouts.email', ['payment-reminder'])
        ->call('createDocuments')
        ->assertDispatched(
            'createFromSession',
            fn (string $event, array $params): bool => session()->get($params['key'])[0]['to']
                === [$edited ?? 'second@example.com']
        );
})->with([null, 'edited@example.com']);

test('shows one page of groups while the totals cover all due invoices', function (): void {
    $orders = createDueReminderOrders(5);

    $component = Livewire::test(PaymentReminderRun::class, ['perPage' => 2])
        ->assertSet('groups', fn (array $groups): bool => array_column($groups, 'contact_id')
            === $orders->take(2)->pluck('contact_id')->all())
        ->assertSet('totals', fn (array $totals): bool => $totals['groups'] === 5
            && $totals['orders'] === 5
            && bccomp($totals['balance'], '500', 2) === 0)
        ->assertSee($orders[0]->invoice_number)
        ->assertDontSee($orders[2]->invoice_number)
        ->call('gotoPage', 3)
        ->assertSet('groups', fn (array $groups): bool => array_column($groups, 'contact_id')
            === [$orders[4]->contact_id]);

    $component
        ->call('gotoPage', 99)
        ->assertSet('page', 3)
        ->set('search', $orders[0]->invoice_number)
        ->assertSet('page', 1)
        ->assertSet('groups', fn (array $groups): bool => array_column($groups, 'contact_id')
            === [$orders[0]->contact_id]);
});

test('send selected only sends invoices of the visible page', function (): void {
    Queue::fake();
    configureReminderMail();
    $orders = createDueReminderOrders(5);
    $orderIds = $orders->map(fn (Order $order): int => $order->getKey())->all();

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class, ['perPage' => 2])
        ->assertSet('selectedOrders', array_map('strval', array_slice($orderIds, 0, 2)))
        ->set('selectedOrders', array_map('strval', $orderIds))
        ->call('sendSelected')
        ->assertSet('sentOrderIds', array_slice($orderIds, 0, 2))
        ->assertSet('groups', fn (array $groups): bool => array_column($groups, 'contact_id')
            === $orders->slice(2, 2)->pluck('contact_id')->all());

    expect(Queue::pushed(SendPaymentReminderJob::class)->pluck('orderId')->all())
        ->toEqualCanonicalizing(array_slice($orderIds, 0, 2));
});

test('confirming after the page changed does not send the new page', function (): void {
    Queue::fake();
    configureReminderMail();
    $orders = createDueReminderOrders(4);

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class, ['perPage' => 2])
        ->call('gotoPage', 2)
        ->call('sendSelected', $orders->take(2)->map(fn (Order $order): string => (string) $order->getKey())->all())
        ->assertSet('sentOrderIds', [])
        ->assertDispatched('ts-ui:toast', type: 'warning');

    Queue::assertNotPushed(SendPaymentReminderJob::class);
});

test('confirming a group only sends the invoices it showed', function (): void {
    Queue::fake();
    configureReminderMail();
    $contact = Contact::factory()->create();
    $orders = createDueReminderOrders(3, $contact);
    $groupKey = reminderGroupKey($orders[0]);

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->set('search', $orders[0]->invoice_number)
        ->call('sendGroup', $groupKey, [(string) $orders[1]->getKey()])
        ->assertSet('sentOrderIds', [])
        ->assertDispatched('ts-ui:toast', type: 'warning')
        ->set('search', null)
        ->call('sendGroup', $groupKey, [(string) $orders[0]->getKey()])
        ->assertSet('sentOrderIds', [$orders[0]->getKey()]);

    expect(Queue::pushed(SendPaymentReminderJob::class)->pluck('orderId')->all())
        ->toBe([$orders[0]->getKey()]);
});

test('deselected invoices and edited recipients survive changing the page', function (): void {
    Queue::fake();
    configureReminderMail();
    $orders = createDueReminderOrders(4);
    $deselected = $orders[0];
    $edited = $orders[1];

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class, ['perPage' => 2])
        ->set('selectedOrders', [(string) $edited->getKey()])
        ->set('recipientEmails.' . reminderGroupKey($edited), 'edited@example.com')
        ->call('gotoPage', 2)
        ->call('gotoPage', 1)
        ->assertSet('selectedOrders', [(string) $edited->getKey()])
        ->assertSee('Recipient: edited@example.com')
        ->call('sendSelected', [(string) $deselected->getKey(), (string) $edited->getKey()]);

    $jobs = Queue::pushed(SendPaymentReminderJob::class);

    expect($jobs)->toHaveCount(1)
        ->and($jobs->first()->orderId)->toBe($edited->getKey())
        ->and($jobs->first()->recipientOverride)->toBe('edited@example.com');
});

test('confirming twice sends once and does not claim that nothing was sent', function (string $method): void {
    Queue::fake();
    configureReminderMail();
    $contact = Contact::factory()->create();
    $orders = createDueReminderOrders(2, $contact);
    $arguments = array_merge(
        $method === 'sendGroup' ? [reminderGroupKey($orders[0])] : [],
        [[(string) $orders[0]->getKey()]]
    );

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->call($method, ...$arguments)
        ->assertSet('sentOrderIds', [$orders[0]->getKey()])
        ->call($method, ...$arguments)
        ->assertNotDispatched('ts-ui:toast', type: 'warning');

    expect(Queue::pushed(SendPaymentReminderJob::class))->toHaveCount(1);
})->with(['sendSelected', 'sendGroup']);

test('an emptied recipient shows the default address again', function (): void {
    $order = createDueReminderOrders(1)->first();
    $groupKey = reminderGroupKey($order);

    Livewire::test(PaymentReminderRun::class)
        ->set('recipientEmails.' . $groupKey, 'edited@example.com')
        ->call('loadData')
        ->assertSet('recipientEmails.' . $groupKey, 'edited@example.com')
        ->set('recipientEmails.' . $groupKey, '')
        ->call('loadData')
        ->assertSet('recipientEmails.' . $groupKey, 'customer-' . $order->contact_id . '@example.com');
});

test('confirming twice does not claim that nothing was sent when only some invoices were sent', function (): void {
    Queue::fake();
    configureReminderMail();
    $orders = createDueReminderOrders(2);
    $orderIds = $orders->map(fn (Order $order): string => (string) $order->getKey())->all();

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->set('search', $orders[0]->invoice_number)
        ->call('sendSelected', $orderIds)
        ->assertSet('sentOrderIds', [$orders[0]->getKey()])
        ->call('sendSelected', $orderIds)
        ->assertNotDispatched('ts-ui:toast', type: 'warning');
});

test('an outdated list does not send the next reminder level', function (string $method): void {
    Queue::fake();
    configureReminderMail();
    PaymentReminderText::factory()->create([
        'reminder_level' => 2,
        'email_template_id' => EmailTemplate::factory()->create()->getKey(),
    ]);
    $order = createDueReminderOrders(1)->first();

    $outdatedTab = Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->assertSet('groups.0.next_level', 1);

    Order::query()->whereKey($order->getKey())->update([
        'payment_reminder_current_level' => 1,
        'payment_reminder_next_date' => now()->addDays(14)->toDateString(),
    ]);

    $outdatedTab
        ->call($method, ...($method === 'sendGroup' ? [reminderGroupKey($order)] : []))
        ->assertSet('groups', [])
        ->assertSet('sentOrderIds', [])
        ->assertDispatched('ts-ui:toast', type: 'warning');

    Queue::assertNotPushed(SendPaymentReminderJob::class);
})->with(['sendSelected', 'sendGroup']);

test('an outdated list does not open the mail of the next reminder level', function (): void {
    configureReminderMail();
    $order = createDueReminderOrders(1)->first();

    $outdatedTab = Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->call('editMail', $order->getKey())
        ->set('selectedPrintLayouts.email', ['payment-reminder']);

    Order::query()->whereKey($order->getKey())->update([
        'payment_reminder_current_level' => 1,
        'payment_reminder_next_date' => now()->addDays(14)->toDateString(),
    ]);

    $outdatedTab
        ->call('createDocuments')
        ->assertNotDispatched('createFromSession')
        ->assertDispatched('ts-ui:toast', type: 'warning')
        ->assertSet('groups', []);

    expect(PaymentReminder::query()->where('order_id', $order->getKey())->count())->toBe(0);
});

test('confirming an outdated list twice does not send the next reminder level that is due', function (): void {
    Queue::fake();
    configureReminderMail();
    PaymentReminderText::factory()->create([
        'reminder_level' => 2,
        'email_template_id' => EmailTemplate::factory()->create()->getKey(),
    ]);
    $order = createDueReminderOrders(1)->first();
    $orderIds = [(string) $order->getKey()];

    $outdatedTab = Livewire::actingAs($this->user)->test(PaymentReminderRun::class);

    Order::query()->whereKey($order->getKey())->update(['payment_reminder_current_level' => 1]);

    $outdatedTab
        ->call('sendSelected', $orderIds)
        ->assertSet('groups.0.next_level', 2)
        ->assertSet('selectedOrders', [])
        ->call('sendSelected', $orderIds);

    Queue::assertNotPushed(SendPaymentReminderJob::class);
});

test('invoices held back for a missing reminder text stay selected', function (): void {
    Queue::fake();
    $orderIds = [(string) createDueReminderOrders(1)->first()->getKey()];

    Livewire::actingAs($this->user)
        ->test(PaymentReminderRun::class)
        ->call('sendSelected', $orderIds)
        ->assertSet('sentOrderIds', [])
        ->assertSet('selectedOrders', $orderIds);

    Queue::assertNotPushed(SendPaymentReminderJob::class);
});
