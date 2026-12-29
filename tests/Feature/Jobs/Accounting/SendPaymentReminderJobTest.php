<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Jobs\Accounting\SendPaymentReminderJob;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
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

    $this->order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => true,
        'invoice_number' => 'INV-2026-100',
        'balance' => 100,
        'payment_reminder_current_level' => 0,
        'payment_reminder_next_date' => now()->subDay()->toDateString(),
    ]);

    $this->order->update(['balance' => 100]);
});

test('skips without sending and logs a skip when no reminder text exists for the level', function (): void {
    $orderId = $this->order->getKey();

    (new SendPaymentReminderJob($orderId))->handle();

    // No reminder record remains and the level is not advanced.
    expect(PaymentReminder::query()->where('order_id', $orderId)->count())->toBe(0);

    $order = Order::query()->whereKey($orderId)->first();
    expect($order->payment_reminder_current_level)->toBe(0)
        ->and($order->payment_reminder_next_date?->toDateString())
        ->toBe(now()->subDay()->toDateString());

    // A missing reminder text is a configuration gap, not a delivery failure.
    $logged = Activity::query()
        ->where('subject_type', morph_alias(Order::class))
        ->where('subject_id', $orderId)
        ->where('event', 'payment_reminder_skipped')
        ->exists();

    expect($logged)->toBeTrue();
});

test('fails the job when the reminder mail cannot be sent', function (): void {
    $orderId = $this->order->getKey();

    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => EmailTemplate::factory()->create()->getKey(),
    ]);

    $pendingMail = Mockery::mock();
    $pendingMail->shouldReceive('to', 'cc', 'bcc')->andReturnSelf();
    $pendingMail->shouldReceive('send')
        ->andThrow(new RuntimeException('SMTP connection refused'));

    Mail::shouldReceive('mailer')->andReturn($pendingMail);

    $job = Mockery::mock(SendPaymentReminderJob::class . '[fail]', [$orderId])
        ->shouldAllowMockingProtectedMethods();
    $job->shouldReceive('fail')->once();

    $job->handle();

    // The delivery failure is surfaced, not swallowed as a successful batch job.
    $logged = Activity::query()
        ->where('subject_type', morph_alias(Order::class))
        ->where('subject_id', $orderId)
        ->where('event', 'payment_reminder_send_failed')
        ->exists();

    expect($logged)->toBeTrue()
        ->and(PaymentReminder::query()->where('order_id', $orderId)->count())->toBe(0);
});

test('links the sent reminder mail to the order', function (): void {
    $orderId = $this->order->getKey();

    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => EmailTemplate::factory()->create()->getKey(),
    ]);

    Mail::fake();

    (new SendPaymentReminderJob($orderId))->handle();

    expect(PaymentReminder::query()->where('order_id', $orderId)->count())->toBe(1)
        ->and(Order::query()->whereKey($orderId)->first()->communications()->count())->toBe(1);
});

test('a queued reminder fails without sending when it is no longer due at its level', function (
    int $currentLevel,
    int $daysUntilDue
): void {
    $orderId = $this->order->getKey();

    foreach ([1, 2] as $level) {
        PaymentReminderText::factory()->create([
            'reminder_level' => $level,
            'email_template_id' => EmailTemplate::factory()->create()->getKey(),
        ]);
    }

    Mail::fake();
    Order::query()->whereKey($orderId)->update([
        'payment_reminder_current_level' => $currentLevel,
        'payment_reminder_next_date' => now()->addDays($daysUntilDue)->toDateString(),
    ]);

    $job = Mockery::mock(SendPaymentReminderJob::class . '[fail]', [$orderId, null, 1]);
    $job->shouldReceive('fail')->once();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $orderId)->count())->toBe(0)
        ->and($this->order->communications()->count())->toBe(0);
})->with([
    'level already sent' => [1, -1],
    'postponed' => [0, 1],
]);

test('a reminder fails without sending while another job sends one for the same invoice', function (): void {
    $orderId = $this->order->getKey();
    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => EmailTemplate::factory()->create()->getKey(),
    ]);
    Mail::fake();

    $lock = Cache::lock('payment-reminder-' . $orderId, 60);
    $lock->get();

    $job = Mockery::mock(SendPaymentReminderJob::class . '[fail]', [$orderId, null, 1]);
    $job->shouldReceive('fail')->once();
    $job->handle();

    expect(PaymentReminder::query()->where('order_id', $orderId)->count())->toBe(0);

    $lock->release();
    (new SendPaymentReminderJob($orderId, null, 1))->handle();

    expect(PaymentReminder::query()->where('order_id', $orderId)->count())->toBe(1)
        ->and(Cache::lock('payment-reminder-' . $orderId, 60)->get())->toBeTrue();
});

test('jobs queued without a reminder level still send', function (): void {
    $orderId = $this->order->getKey();
    PaymentReminderText::factory()->create([
        'reminder_level' => 1,
        'email_template_id' => EmailTemplate::factory()->create()->getKey(),
    ]);
    Mail::fake();

    $job = new SendPaymentReminderJob($orderId);
    unset($job->reminderLevel);
    unserialize(serialize($job))->handle();

    expect(PaymentReminder::query()->where('order_id', $orderId)->count())->toBe(1);
});
