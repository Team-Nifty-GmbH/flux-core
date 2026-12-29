<?php

use FluxErp\Actions\Order\ToggleLock;
use FluxErp\Actions\PaymentRun\CreatePaymentRun;
use FluxErp\Actions\PaymentRun\DeletePaymentRun;
use FluxErp\Actions\PaymentRun\UpdatePaymentRun;
use FluxErp\Actions\Transaction\DeleteTransaction;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\DataTables\PaymentRunList;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentRun;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Pivots\OrderTransaction;
use FluxErp\Models\PriceList;
use FluxErp\Models\Transaction;
use FluxErp\States\Order\PaymentState\InOpenPaymentRun;
use FluxErp\States\Order\PaymentState\InPayment;
use FluxErp\States\Order\PaymentState\Open;
use FluxErp\States\Order\PaymentState\Overpaid;
use FluxErp\States\Order\PaymentState\Paid;
use FluxErp\States\Order\PaymentState\PartialPaid;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    $contact = Contact::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create();

    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
        'is_hidden' => false,
    ]);

    $this->order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => $orderType->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    Order::query()
        ->whereKey($this->order->getKey())
        ->update([
            'invoice_number' => 'RE-1',
            'total_gross_price' => 404.12,
            'balance' => 404.12,
        ]);

    $this->assignPayment = function (float $amount): void {
        OrderTransaction::query()->create([
            'order_id' => $this->order->getKey(),
            'transaction_id' => Transaction::factory()
                ->create(['amount' => $amount, 'contact_bank_connection_id' => null])
                ->getKey(),
            'amount' => $amount,
            'is_accepted' => true,
        ]);
    };
});

test('a paid invoice is paid', function (): void {
    ($this->assignPayment)(404.12);

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(Paid::class);
});

test('a partially paid invoice is partially paid', function (): void {
    ($this->assignPayment)(100);

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(PartialPaid::class);
});

test('an invoice paid twice is overpaid', function (): void {
    ($this->assignPayment)(404.12);
    ($this->assignPayment)(404.12);

    $order = $this->order->refresh();

    expect($order->payment_state)->toBeInstanceOf(Overpaid::class)
        ->and($order->balance)->toEqual(-404.12);
});

test('a pending assignment next to the payment does not count as paid', function (): void {
    OrderTransaction::query()->create([
        'order_id' => $this->order->getKey(),
        'transaction_id' => Transaction::factory()
            ->create(['amount' => 404.12, 'contact_bank_connection_id' => null])
            ->getKey(),
        'amount' => 404.12,
        'is_accepted' => false,
    ]);

    ($this->assignPayment)(404.12);

    $order = $this->order->refresh();

    expect($order->payment_state)->toBeInstanceOf(Paid::class)
        ->and($order->balance)->toEqual(0);
});

test('withdrawing the acceptance of the payment reopens the invoice', function (): void {
    ($this->assignPayment)(404.12);

    OrderTransaction::query()
        ->where('order_id', $this->order->getKey())
        ->sole()
        ->update(['is_accepted' => false]);

    $order = $this->order->refresh();

    expect($order->payment_state)->toBeInstanceOf(Open::class)
        ->and($order->balance)->toEqual(404.12);
});

test('an invoice whose payment was charged back is open again', function (): void {
    ($this->assignPayment)(404.12);
    ($this->assignPayment)(-404.12);

    $order = $this->order->refresh();

    expect($order->payment_state)->toBeInstanceOf(Open::class)
        ->and($order->balance)->toEqual(404.12);
});

test('refunding the overpayment makes the invoice paid', function (): void {
    ($this->assignPayment)(404.12);
    ($this->assignPayment)(404.12);
    ($this->assignPayment)(-404.12);

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(Paid::class);
});

test('a purchase invoice paid twice is overpaid', function (): void {
    turnIntoPurchaseInvoice($this->order);

    ($this->assignPayment)(-100);
    ($this->assignPayment)(-100);

    $order = $this->order->refresh();

    expect($order->payment_state)->toBeInstanceOf(Overpaid::class)
        ->and($order->balance)->toEqual(100);
});

test('the supplier refunding an overpaid purchase invoice makes it paid', function (): void {
    turnIntoPurchaseInvoice($this->order);

    ($this->assignPayment)(-100);
    ($this->assignPayment)(-100);
    ($this->assignPayment)(100);

    $order = $this->order->refresh();

    expect($order->payment_state)->toBeInstanceOf(Paid::class)
        ->and($order->balance)->toEqual(0);
});

test('a purchase invoice whose payment was charged back is open again', function (): void {
    turnIntoPurchaseInvoice($this->order);

    ($this->assignPayment)(-100);
    ($this->assignPayment)(100);

    $order = $this->order->refresh();

    expect($order->payment_state)->toBeInstanceOf(Open::class)
        ->and($order->balance)->toEqual(-100);
});

function turnIntoPurchaseInvoice(Order $order): void
{
    Order::query()
        ->whereKey($order->getKey())
        ->update([
            'order_type_id' => OrderType::factory()
                ->create([
                    'order_type_enum' => OrderTypeEnum::Purchase,
                    'is_active' => true,
                    'is_hidden' => false,
                ])
                ->getKey(),
            'total_gross_price' => -100,
            'balance' => -100,
        ]);
}

test('deleting the paying transaction removes its assignment and reopens the invoice', function (): void {
    ($this->assignPayment)(404.12);
    $transaction = $this->order->refresh()->transactions()->sole();

    DeleteTransaction::make(['id' => $transaction->getKey()])->validate()->execute();

    expect(OrderTransaction::query()->where('transaction_id', $transaction->getKey())->exists())->toBeFalse()
        ->and($this->order->refresh()->payment_state)->toBeInstanceOf(Open::class);
});

test('deleting a transaction with a pending assignment recalculates the invoice', function (): void {
    $transaction = Transaction::factory()->create(['amount' => 404.12, 'contact_bank_connection_id' => null]);
    OrderTransaction::query()->create([
        'order_id' => $this->order->getKey(),
        'transaction_id' => $transaction->getKey(),
        'amount' => 404.12,
        'is_accepted' => false,
    ]);
    $this->order->refresh()->calculatePaymentState()->save();

    DeleteTransaction::make(['id' => $transaction->getKey()])->validate()->execute();

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(Open::class);
});

test('deleting a transaction assigned to a deleted order removes the assignment', function (): void {
    ($this->assignPayment)(404.12);
    $transaction = $this->order->refresh()->transactions()->sole();
    Order::query()->whereKey($this->order->getKey())->update(['deleted_at' => now()]);

    DeleteTransaction::make(['id' => $transaction->getKey()])->validate()->execute();

    expect(OrderTransaction::query()->where('transaction_id', $transaction->getKey())->exists())->toBeFalse()
        ->and(Transaction::onlyTrashed()->whereKey($transaction->getKey())->exists())->toBeTrue()
        ->and(Order::withTrashed()->whereKey($this->order->getKey())->first()->payment_state)->toBeInstanceOf(Open::class);
});

test('recalculating a locked invoice settles a stale overpaid state once the balance is zero', function (): void {
    $order = $this->order;

    OrderPosition::factory()->create([
        'order_id' => $order->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'amount' => 1,
        'unit_net_price' => 100,
        'unit_gross_price' => 100,
        'total_net_price' => 100,
        'total_gross_price' => 100,
        'vat_rate_percentage' => 0,
    ]);

    ($this->assignPayment)(100);

    Order::query()
        ->whereKey($order->getKey())
        ->update([
            'payment_state' => Overpaid::$name,
            'balance' => -0.01,
        ]);

    ToggleLock::make(['id' => $order->getKey(), 'is_locked' => true])
        ->validate()
        ->execute();

    $order->refresh();

    expect(bccomp((string) $order->balance, '0', 2))->toBe(0)
        ->and($order->payment_state)->toBeInstanceOf(Paid::class);
});

test('a partially paid invoice enters a payment run with its open balance', function (): void {
    ($this->assignPayment)(100);

    $paymentRun = CreatePaymentRun::make([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 304.12],
        ],
    ])
        ->validate()
        ->execute();

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(InOpenPaymentRun::class);

    $this->order->calculatePaymentState()->save();

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(InOpenPaymentRun::class)
        ->and($paymentRun->orders()->whereKey($this->order->getKey())->exists())->toBeTrue();
});

test('a partially paid invoice returns to partially paid when its payment run ends', function (Closure $end): void {
    ($this->assignPayment)(100);

    $paymentRun = CreatePaymentRun::make([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 304.12],
        ],
    ])
        ->validate()
        ->execute();

    $end($paymentRun, $this->order);

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(PartialPaid::class)
        ->and($this->order->balance)->toEqual(304.12);
})->with([
    'deleted' => function ($paymentRun): void {
        DeletePaymentRun::make(['id' => $paymentRun->getKey()])->validate()->execute();
    },
    'discarded' => function ($paymentRun): void {
        UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'pending'])->validate()->execute();
        UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'discarded'])->validate()->execute();
    },
    'not successful' => function ($paymentRun): void {
        UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'pending'])->validate()->execute();
        UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'not_successful'])->validate()->execute();
    },
    'order removed' => function ($paymentRun, $order): void {
        $paymentRun->orders()->detach($order->getKey());
    },
]);

test('an invoice in a sent payment run becomes partially paid when part of the run amount arrives', function (): void {
    $paymentRun = CreatePaymentRun::make([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 100],
        ],
    ])
        ->validate()
        ->execute();

    UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'pending'])->validate()->execute();

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(InPayment::class);

    ($this->assignPayment)(100);

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(PartialPaid::class)
        ->and($this->order->balance)->toEqual(304.12);
});

test('saving an open payment run refuses an amount above the open balance', function (): void {
    $paymentRun = CreatePaymentRun::make([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 404.12],
        ],
    ])
        ->validate()
        ->execute();

    ($this->assignPayment)(100);

    expect(fn () => UpdatePaymentRun::make([
        'id' => $paymentRun->getKey(),
        'instructed_execution_date' => now()->addDay()->toDateString(),
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'RE-1');

    expect($paymentRun->refresh()->state->getValue())->toBe('open');
});

test('a bank answer is recorded on a payment run whatever was paid since', function (): void {
    $paymentRun = CreatePaymentRun::make([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 404.12],
        ],
    ])
        ->validate()
        ->execute();

    ($this->assignPayment)(100);

    UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'pending'])->validate()->execute();

    expect($paymentRun->refresh()->state->getValue())->toBe('pending');
});

test('an invoice in an active payment run cannot enter a second one', function (): void {
    $paymentRun = CreatePaymentRun::make([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 404.12],
        ],
    ])
        ->validate()
        ->execute();

    UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'pending'])->validate()->execute();

    ($this->assignPayment)(50);

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(PartialPaid::class);

    CreatePaymentRun::assertValidationErrors([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 354.12],
        ],
    ], 'positions.0.orders.0.order_id');
});

test('removing a partially paid invoice from a payment run keeps it partially paid', function (): void {
    ($this->assignPayment)(100);

    $paymentRun = CreatePaymentRun::make([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 304.12],
        ],
    ])
        ->validate()
        ->execute();

    Livewire::test(PaymentRunList::class)
        ->call('edit', $paymentRun)
        ->call('removeOrder', $this->order->getKey())
        ->assertOk();

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(PartialPaid::class)
        ->and($this->order->balance)->toEqual(304.12);
});

test('a returned debit can be collected again', function (): void {
    $paymentRun = CreatePaymentRun::make([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 404.12],
        ],
    ])
        ->validate()
        ->execute();

    UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'pending'])->validate()->execute();

    ($this->assignPayment)(404.12);

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(Paid::class);

    ($this->assignPayment)(-404.12);

    expect($this->order->refresh()->payment_state)->toBeInstanceOf(Open::class);

    $secondRun = CreatePaymentRun::make([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 404.12],
        ],
    ])
        ->validate()
        ->execute();

    expect($secondRun->orders()->whereKey($this->order->getKey())->exists())->toBeTrue();
});

test('a payment run that is sent again is checked again', function (Closure $meanwhile): void {
    $paymentRun = CreatePaymentRun::make([
        'payment_run_type_enum' => 'direct_debit',
        'orders' => [
            ['order_id' => $this->order->getKey(), 'amount' => 404.12],
        ],
    ])
        ->validate()
        ->execute();

    UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'pending'])->validate()->execute();
    UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'not_successful'])->validate()->execute();

    $meanwhile($this);

    expect(fn () => UpdatePaymentRun::make([
        'id' => $paymentRun->getKey(),
        'instructed_execution_date' => now()->addDay()->toDateString(),
    ])
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class, 'RE-1');
})->with([
    'paid by transfer' => function ($test): void {
        ($test->assignPayment)(404.12);
    },
    'in another run' => function ($test): void {
        CreatePaymentRun::make([
            'payment_run_type_enum' => 'direct_debit',
            'orders' => [
                ['order_id' => $test->order->getKey(), 'amount' => 404.12],
            ],
        ])
            ->validate()
            ->execute();
    },
]);

test('existing payment runs release orders that were already booked', function (string $orderState, string $runState, bool $settled): void {
    DB::table('orders')->where('id', $this->order->getKey())->update(['payment_state' => $orderState]);

    $paymentRunId = PaymentRun::query()
        ->create(['payment_run_type_enum' => 'direct_debit', 'state' => $runState])
        ->getKey();

    DB::table('order_payment_run')->insert([
        'order_id' => $this->order->getKey(),
        'payment_run_id' => $paymentRunId,
        'amount' => 404.12,
    ]);

    (require __DIR__ . '/../../../../database/migrations/2026_12_19_000002_settle_booked_orders_in_payment_runs.php')
        ->up();

    expect((bool) DB::table('order_payment_run')->where('payment_run_id', $paymentRunId)->value('is_settled'))
        ->toBe($settled);
})->with([
    'paid in a pending run' => ['paid', 'pending', true],
    'overpaid in a successful run' => ['overpaid', 'successful', true],
    'open after a returned debit in a pending run' => ['open', 'pending', true],
    'open in a discarded run' => ['open', 'discarded', false],
    'partially paid in an open run' => ['partial_paid', 'open', false],
    'in a pending run' => ['in_payment', 'pending', false],
]);
