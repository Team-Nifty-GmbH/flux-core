<?php

use FluxErp\Enums\PaymentRunTypeEnum;
use FluxErp\Livewire\DataTables\PaymentRunList;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentRun;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Tenant;
use FluxErp\States\PaymentRun\Pending;
use FluxErp\States\PaymentRun\Successful;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(PaymentRunList::class)
        ->assertOk();
});

test('edit loads orders into payment run form', function (): void {
    $paymentRun = PaymentRun::query()->create([
        'payment_run_type_enum' => 'money_transfer',
        'state' => 'open',
    ]);

    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $orderType = OrderType::factory()->create();
    $order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'tenant_id' => Tenant::default()->getKey(),
        'language_id' => Language::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'order_type_id' => $orderType->getKey(),
    ]);
    $paymentRun->orders()->attach($order->getKey(), ['amount' => '100.00']);

    $component = Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->assertOpensModal('execute-payment-run');

    $orders = $component->get('paymentRunForm.orders');

    expect($orders)->toBeArray()
        ->and($orders)->not->toBeEmpty()
        ->and($orders[0]['id'])->toBe($order->getKey());
});

test('edit is renderless so it does not trigger empty re-render', function (): void {
    $paymentRun = PaymentRun::query()->create([
        'payment_run_type_enum' => 'money_transfer',
        'state' => 'open',
    ]);

    // DataTable.dehydrate() clears $this->data after each render.
    // If edit() triggers a re-render, render() sees initialized=true,
    // skips loadData(), and renders with empty data → table goes blank.
    // edit() must be #[Renderless] to avoid this.
    $component = Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun);

    $method = new ReflectionMethod(PaymentRunList::class, 'edit');
    $attributes = $method->getAttributes(\Livewire\Attributes\Renderless::class);

    expect($attributes)->not->toBeEmpty('edit() must have #[Renderless] to prevent clearing table data');
});

test('the list carries the total amount of a payment run', function (): void {
    $paymentRun = PaymentRun::query()->create([
        'payment_run_type_enum' => 'money_transfer',
        'state' => 'open',
    ]);

    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $orderType = OrderType::factory()->create();

    $orderData = [
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'tenant_id' => Tenant::default()->getKey(),
        'language_id' => Language::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'order_type_id' => $orderType->getKey(),
    ];

    $paymentRun->orders()->attach(Order::factory()->create($orderData)->getKey(), ['amount' => '100.00']);
    $paymentRun->orders()->attach(Order::factory()->create($orderData)->getKey(), ['amount' => '250.50']);

    expect((float) $paymentRun->refresh()->total_amount)->toBe(350.50);
});

test('removing an order updates the stored total', function (): void {
    $paymentRun = PaymentRun::query()->create([
        'payment_run_type_enum' => 'money_transfer',
        'state' => 'open',
    ]);

    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $orderType = OrderType::factory()->create();

    $orderData = [
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'tenant_id' => Tenant::default()->getKey(),
        'language_id' => Language::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'order_type_id' => $orderType->getKey(),
    ];

    $stays = Order::factory()->create($orderData);
    $goes = Order::factory()->create($orderData);

    $paymentRun->orders()->attach($stays->getKey(), ['amount' => '100.00']);
    $paymentRun->orders()->attach($goes->getKey(), ['amount' => '250.50']);

    $paymentRun->orders()->detach($goes->getKey());

    expect((float) $paymentRun->refresh()->total_amount)->toBe(100.0);
});

test('the total amount is enabled by default', function (): void {
    expect((new PaymentRunList())->enabledCols)->toContain('total_amount');
});

test('download streams the pain.001 file and marks the run exported', function (): void {
    $paymentRun = makeForeignTransferRun();

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->call('downloadForeignTransferFile')
        ->assertFileDownloaded('payment-run-' . $paymentRun->getKey() . '.xml', contentType: 'application/xml')
        ->assertNotDispatched('ts-ui:toast')
        ->assertSet('paymentRunForm.state', 'pending')
        ->assertNotSet('paymentRunForm.exported_at', null);

    expect($paymentRun->refresh()->exported_at)->not->toBeNull()
        ->and($paymentRun->state)->toBeInstanceOf(Pending::class);
});

test('second download is identical and warns about uploading twice', function (): void {
    $paymentRun = makeForeignTransferRun();

    $component = Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->call('downloadForeignTransferFile');
    $first = $component->effects['download']['content'];
    $exportedAt = $paymentRun->refresh()->exported_at;

    $this->travel(1)->hours();

    $component = Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->call('downloadForeignTransferFile')
        ->assertToastNotification(type: 'warning');

    expect($component->effects['download']['content'])->toBe($first)
        ->and($paymentRun->refresh()->exported_at->toIso8601String())->toBe($exportedAt->toIso8601String());
});

test('download with incomplete bank data shows an error instead of a file', function (): void {
    $paymentRun = makeForeignTransferRun();
    $paymentRun->orders()->first()->update(['account_number' => null]);

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->call('downloadForeignTransferFile')
        ->assertToastNotification(type: 'error')
        ->assertNoFileDownloaded();

    expect($paymentRun->refresh()->exported_at)->toBeNull();
});

test('cannot remove order after export', function (): void {
    $paymentRun = makeForeignTransferRun();
    $order = $paymentRun->orders()->first();

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->call('downloadForeignTransferFile')
        ->call('removeOrder', $order->getKey())
        ->assertReturned(false)
        ->assertToastNotification(type: 'error');

    expect($paymentRun->orders()->whereKey($order->getKey())->exists())->toBeTrue();
});

test('executed at bank marks a pending run successful', function (): void {
    $paymentRun = makeForeignTransferRun();

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->call('downloadForeignTransferFile')
        ->call('markForeignTransferExecuted')
        ->assertReturned(true);

    expect($paymentRun->refresh()->state)->toBeInstanceOf(Successful::class);
});

test('executed at bank refuses a pending run that is not a foreign transfer', function (): void {
    $paymentRun = makeForeignTransferRun();
    PaymentRun::query()->whereKey($paymentRun->getKey())->update([
        'payment_run_type_enum' => PaymentRunTypeEnum::MoneyTransfer,
        'state' => Pending::$name,
    ]);

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun->refresh())
        ->call('markForeignTransferExecuted')
        ->assertReturned(false)
        ->assertToastNotification(type: 'error');

    expect($paymentRun->refresh()->state)->toBeInstanceOf(Pending::class);
});

test('download saves unsaved form changes before the first export', function (): void {
    $paymentRun = makeForeignTransferRun();
    $date = now()->addDays(5)->toDateString();

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->set('paymentRunForm.instructed_execution_date', $date)
        ->call('downloadForeignTransferFile')
        ->assertFileDownloaded('payment-run-' . $paymentRun->getKey() . '.xml');

    expect($paymentRun->refresh()->instructed_execution_date->toDateString())->toBe($date);
});

test('an exported payment run cannot be deleted from the modal', function (): void {
    $paymentRun = makeForeignTransferRun();

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->call('downloadForeignTransferFile')
        ->call('delete')
        ->assertReturned(false)
        ->assertHasErrors('paymentRunForm.id');

    expect(PaymentRun::query()->whereKey($paymentRun->getKey())->exists())->toBeTrue();
});

test('the run modal flags only payments strictly above 50,000 for AWV', function (): void {
    $paymentRun = makeForeignTransferRun();
    $order = $paymentRun->orders()->first();
    $paymentRun->orders()->updateExistingPivot($order->getKey(), ['amount' => '50000.00']);

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->assertSet('paymentRunForm.orders.0.awv_hint', false);

    $paymentRun->orders()->updateExistingPivot($order->getKey(), ['amount' => '50000.01']);

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->assertSet('paymentRunForm.orders.0.awv_hint', true);
});

test('an order cannot be removed from a run that was sent to the bank', function (): void {
    $paymentRun = PaymentRun::query()->create([
        'payment_run_type_enum' => 'money_transfer',
        'state' => 'pending',
    ]);

    $contact = Contact::factory()->create();
    $order = Order::factory()->create([
        'address_invoice_id' => Address::factory()->create(['contact_id' => $contact->getKey()])->getKey(),
        'contact_id' => $contact->getKey(),
        'tenant_id' => Tenant::default()->getKey(),
        'language_id' => Language::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'order_type_id' => OrderType::factory()->create()->getKey(),
    ]);
    $paymentRun->orders()->attach($order->getKey(), ['amount' => '100.00']);

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->assertSet('isSentToBank', true)
        ->call('removeOrder', $order->getKey())
        ->assertReturned(false);

    expect($paymentRun->orders()->count())->toBe(1);
});
