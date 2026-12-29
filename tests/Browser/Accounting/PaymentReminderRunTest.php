<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;

function createDueReminderGroup(): string
{
    $contact = Contact::factory()->create();
    $attributes = [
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
        'contact_id' => $contact->getKey(),
        'address_invoice_id' => Address::factory()->create([
            'contact_id' => $contact->getKey(),
            'email_primary' => 'reminder@example.com',
            'is_main_address' => true,
            'is_invoice_address' => true,
        ])->getKey(),
        'is_locked' => true,
        'payment_reminder_current_level' => 0,
    ];

    foreach (['INV-1', 'INV-2'] as $invoiceNumber) {
        $order = Order::factory()->create(array_merge($attributes, ['invoice_number' => $invoiceNumber]));

        Order::query()->whereKey($order->getKey())->update([
            'balance' => 100,
            'payment_state' => 'open',
            'payment_reminder_next_date' => now()->subDay()->toDateString(),
        ]);
    }

    return $contact->getKey() . '-1-' . $attributes['address_invoice_id'];
}

test('the group checkbox selects and deselects all invoices of the group', function (): void {
    $group = '[wire\\:key="group-' . createDueReminderGroup() . '"]';
    $groupCheckbox = $group . ' input[title]';
    $checked = 'Array.from(document.querySelectorAll(' . json_encode($group . ' input[type=checkbox]')
        . ')).map((checkbox) => checkbox.checked)';

    $page = visit(route('accounting.payment-reminder-run'))
        ->assertNoSmoke()
        ->assertScript($checked, [true, true, true]);

    $page->click($groupCheckbox)
        ->assertScript($checked, [false, false, false])
        ->click($groupCheckbox)
        ->assertScript($checked, [true, true, true]);

    $page->script('document.querySelectorAll(' . json_encode($group . ' input[type=checkbox]') . ')[1].click()');

    $page->assertScript($checked, [false, false, true])
        ->click($groupCheckbox)
        ->assertScript($checked, [true, true, true]);
});

test('the collapsed group shows the recipient that is typed in', function (): void {
    $groupKey = createDueReminderGroup();
    $group = '[wire\\:key="group-' . $groupKey . '"]';

    visit(route('accounting.payment-reminder-run'))
        ->assertNoSmoke()
        ->assertSeeIn($group, 'Recipient: reminder@example.com')
        ->click($group . ' .truncate')
        ->fill($group . ' input[type=email]', 'edited@example.com')
        ->assertSeeIn($group, 'Recipient: edited@example.com')
        ->fill($group . ' input[type=email]', '')
        ->assertSeeIn($group, 'Recipient: reminder@example.com');
});
