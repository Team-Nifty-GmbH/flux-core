<?php

use FluxErp\Actions\PaymentRun\CreatePaymentRun;
use FluxErp\Actions\PaymentRun\DeletePaymentRun;
use FluxErp\Actions\PaymentRun\UpdatePaymentRun;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentRun;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Scopes\UserTenantScope;
use FluxErp\Models\Tenant;
use FluxErp\States\Order\PaymentState\InOpenPaymentRun;
use FluxErp\States\Order\PaymentState\InPayment;
use FluxErp\States\Order\PaymentState\Open;
use FluxErp\States\Order\PaymentState\PartialPaid;
use Illuminate\Support\Facades\Context;

function createOrderForPaymentRun(object $testContext): array
{
    $bankConnection = BankConnection::factory()->create();
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $orderType = OrderType::factory()->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true]);
    $paymentType = PaymentType::factory()->hasAttached($testContext->dbTenant, relationship: 'tenants')->create();
    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $testContext->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $testContext->defaultLanguage->getKey(),
        'invoice_number' => 'RE-' . fake()->unique()->numberBetween(),
        'total_gross_price' => -100,
    ]);

    return [$bankConnection, $order];
}

test('create payment run', function (): void {
    $bankConnection = BankConnection::factory()->create();
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $orderType = OrderType::factory()->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true]);
    $paymentType = PaymentType::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();
    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'invoice_number' => 'RE-' . fake()->unique()->numberBetween(),
        'total_gross_price' => -100,
    ]);

    $run = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ])->validate()->execute();

    expect($run)->bank_connection_id->toBe($bankConnection->getKey());
});

test('create payment run requires positions and payment_run_type_enum', function (): void {
    CreatePaymentRun::assertValidationErrors([], ['positions', 'payment_run_type_enum']);
});

test('create payment run rejects an amount in exponent notation', function (): void {
    [, $order] = createOrderForPaymentRun($this);

    CreatePaymentRun::assertValidationErrors([
        'payment_run_type_enum' => 'money_transfer',
        'positions' => [
            ['orders' => [['order_id' => $order->getKey(), 'amount' => '1e3']]],
        ],
    ], ['positions.0.orders.0.amount']);
});

test('delete payment run', function (): void {
    $bankConnection = BankConnection::factory()->create();
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $orderType = OrderType::factory()->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true]);
    $paymentType = PaymentType::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();
    $order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'invoice_number' => 'RE-' . fake()->unique()->numberBetween(),
        'total_gross_price' => 50,
    ]);

    $run = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'direct_debit',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => 50.00],
        ],
    ])->validate()->execute();

    expect(DeletePaymentRun::make(['id' => $run->getKey()])
        ->validate()->execute())->toBeTrue();
});

test('create payment run transitions orders to InOpenPaymentRun', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ])->validate()->execute();

    $order->refresh();

    expect($order->payment_state)->toBeInstanceOf(InOpenPaymentRun::class);
});

test('update payment run to pending transitions orders to InPayment', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    $run = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ])->validate()->execute();

    UpdatePaymentRun::make([
        'id' => $run->getKey(),
        'state' => 'pending',
    ])->validate()->execute();

    $order->refresh();

    expect($order->payment_state)->toBeInstanceOf(InPayment::class);
});

test('update payment run to successful transitions orders to InPayment', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    $run = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ])->validate()->execute();

    UpdatePaymentRun::make([
        'id' => $run->getKey(),
        'state' => 'pending',
    ])->validate()->execute();

    UpdatePaymentRun::make([
        'id' => $run->getKey(),
        'state' => 'successful',
    ])->validate()->execute();

    $order->refresh();

    expect($order->payment_state)->toBeInstanceOf(InPayment::class);
});

test('update payment run to not_successful transitions orders to Open', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    $run = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ])->validate()->execute();

    UpdatePaymentRun::make([
        'id' => $run->getKey(),
        'state' => 'pending',
    ])->validate()->execute();

    UpdatePaymentRun::make([
        'id' => $run->getKey(),
        'state' => 'not_successful',
    ])->validate()->execute();

    $order->refresh();

    expect($order->payment_state)->toBeInstanceOf(Open::class);
});

test('update payment run to discarded transitions orders to Open', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    $run = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ])->validate()->execute();

    UpdatePaymentRun::make([
        'id' => $run->getKey(),
        'state' => 'pending',
    ])->validate()->execute();

    UpdatePaymentRun::make([
        'id' => $run->getKey(),
        'state' => 'discarded',
    ])->validate()->execute();

    $order->refresh();

    expect($order->payment_state)->toBeInstanceOf(Open::class);
});

test('delete payment run transitions orders to Open', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    $run = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ])->validate()->execute();

    $order->refresh();
    expect($order->payment_state)->toBeInstanceOf(InOpenPaymentRun::class);

    DeletePaymentRun::make(['id' => $run->getKey()])
        ->validate()->execute();

    $order->refresh();

    expect($order->payment_state)->toBeInstanceOf(Open::class);
});

test('delete payment run refuses a run that was sent to the bank', function (string $state): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    $run = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ])->validate()->execute();

    UpdatePaymentRun::make(['id' => $run->getKey(), 'state' => $state])->validate()->execute();

    expect($order->refresh()->payment_state)->toBeInstanceOf(InPayment::class);

    DeletePaymentRun::assertValidationErrors(['id' => $run->getKey()], ['state']);
    // opening it again would make it deletable
    UpdatePaymentRun::assertValidationErrors(['id' => $run->getKey(), 'state' => 'open'], ['state']);

    expect($run->fresh())->not->toBeNull()
        ->and($order->refresh()->payment_state)->toBeInstanceOf(InPayment::class);
})->with(['pending', 'successful']);

test('delete payment run accepts a run the bank refused', function (string $state): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    $run = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ])->validate()->execute();

    UpdatePaymentRun::make(['id' => $run->getKey(), 'state' => 'pending'])->validate()->execute();
    UpdatePaymentRun::make(['id' => $run->getKey(), 'state' => $state])->validate()->execute();

    expect(DeletePaymentRun::make(['id' => $run->getKey()])->validate()->execute())->toBeTrue()
        ->and($order->refresh()->payment_state)->toBeInstanceOf(Open::class);
})->with(['not_successful', 'discarded']);

test('a state change reaches the orders of every tenant', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);
    $otherTenant = Tenant::factory()->create();
    [, $otherOrder] = createOrderForPaymentRun($this);
    $otherOrder->tenant_id = $otherTenant->getKey();
    $otherOrder->saveQuietly();

    // Runs created before the tenant check may hold orders of several tenants
    $run = PaymentRun::query()->create([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'state' => 'open',
    ]);
    $run->orders()->attach([
        $order->getKey() => ['amount' => 100],
        $otherOrder->getKey() => ['amount' => 100],
    ]);
    Order::query()
        ->whereKey([$order->getKey(), $otherOrder->getKey()])
        ->update(['payment_state' => InOpenPaymentRun::$name]);

    $this->user->tenants()->sync([$this->dbTenant->getKey()]);
    Context::forget('user_tenant_ids');

    expect(Order::query()->whereKey($otherOrder->getKey())->exists())->toBeFalse();

    $state = fn (Order $order) => Order::query()
        ->withoutGlobalScope(UserTenantScope::class)
        ->whereKey($order->getKey())
        ->first()
        ->payment_state;

    UpdatePaymentRun::make(['id' => $run->getKey(), 'state' => 'pending'])->validate()->execute();

    expect($state($order))->toBeInstanceOf(InPayment::class)
        ->and($state($otherOrder))->toBeInstanceOf(InPayment::class);

    UpdatePaymentRun::make(['id' => $run->getKey(), 'state' => 'not_successful'])->validate()->execute();

    expect($state($order))->toBeInstanceOf(Open::class)
        ->and($state($otherOrder))->toBeInstanceOf(Open::class);
});

test('create payment run with a netted position', function (): void {
    $invoice = createPaymentRunOrder(OrderTypeEnum::Purchase, '-1000.00');
    $creditNote = createPaymentRunOrder(OrderTypeEnum::PurchaseRefund, '200.00', [
        'contact_id' => $invoice->contact_id,
    ]);

    $run = CreatePaymentRun::make([
        'payment_run_type_enum' => 'money_transfer',
        'positions' => [
            [
                'contact_id' => $invoice->contact_id,
                'iban' => 'DE89370400440532013000',
                'account_holder' => 'Muster GmbH',
                'purpose' => 'RE-1, GS-1',
                'orders' => [
                    ['order_id' => $invoice->getKey(), 'amount' => -1000],
                    ['order_id' => $creditNote->getKey(), 'amount' => 200],
                ],
            ],
        ],
    ])->validate()->execute();

    $position = $run->positions()->first();

    expect($run->positions()->count())->toBe(1)
        ->and($position->amount)->toEqual('-800.00')
        ->and($position->end_to_end_id)->toBe('PR' . $run->getKey() . '-' . $position->getKey())
        ->and($position->orders()->count())->toBe(2)
        ->and($invoice->fresh()->payment_state)->toBeInstanceOf(InOpenPaymentRun::class)
        ->and($creditNote->fresh()->payment_state)->toBeInstanceOf(InOpenPaymentRun::class);
});

test('the stored purpose of a created payment run contains the position end_to_end_id once the documents overflow the limit', function (): void {
    $contactId = Contact::factory()->create()->getKey();
    $orders = collect(range(1, 30))->map(fn (int $i) => createPaymentRunOrder(
        OrderTypeEnum::Purchase,
        '-100.00',
        [
            'contact_id' => $contactId,
            'invoice_number' => 'RE-2026-' . str_pad((string) $i, 6, '0', STR_PAD_LEFT),
        ]
    ));

    $run = CreatePaymentRun::make([
        'payment_run_type_enum' => 'money_transfer',
        'positions' => [
            [
                'contact_id' => $orders->first()->contact_id,
                'iban' => 'DE89370400440532013000',
                'orders' => $orders
                    ->map(fn (Order $order) => ['order_id' => $order->getKey(), 'amount' => -100.00])
                    ->all(),
            ],
        ],
    ])->validate()->execute();

    $position = $run->positions()->sole();

    expect($position->purpose)->toContain($position->end_to_end_id)
        ->and(mb_strlen($position->purpose))->toBeLessThanOrEqual(140);
});

test('a money transfer position pointing the wrong way is rejected', function (): void {
    $order = createPaymentRunOrder(OrderTypeEnum::Order);

    CreatePaymentRun::assertValidationErrors([
        'payment_run_type_enum' => 'money_transfer',
        'positions' => [
            [
                'contact_id' => $order->contact_id,
                'iban' => 'DE89370400440532013000',
                'orders' => [
                    ['order_id' => $order->getKey(), 'amount' => 100.00],
                ],
            ],
        ],
    ], ['positions.0.orders']);
});

test('create payment run still accepts the flat orders payload', function (): void {
    $order = createPaymentRunOrder(OrderTypeEnum::Order, '-100.00', [
        'iban' => 'DE89370400440532013000',
        'invoice_number' => 'RE-2024-001',
    ]);

    $run = CreatePaymentRun::make([
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ])->validate()->execute();

    $position = $run->positions()->first();

    expect($run->positions()->count())->toBe(1)
        ->and($position->amount)->toEqual('-100.00')
        ->and($position->iban)->toBe($order->iban)
        ->and($position->purpose)->toBe($order->invoice_number);
});

test('an order must not appear twice in the same payment run', function (): void {
    $order = createPaymentRunOrder(OrderTypeEnum::Order);

    CreatePaymentRun::assertValidationErrors([
        'payment_run_type_enum' => 'money_transfer',
        'positions' => [
            [
                'contact_id' => $order->contact_id,
                'iban' => 'DE89370400440532013000',
                'orders' => [
                    ['order_id' => $order->getKey(), 'amount' => -100],
                ],
            ],
            [
                'contact_id' => $order->contact_id,
                'iban' => 'DE02120300000000202051',
                'orders' => [
                    ['order_id' => $order->getKey(), 'amount' => -200],
                ],
            ],
        ],
    ], ['positions.1.orders.0.order_id']);
});

test('a position amount beyond the open balance of its order is rejected', function (
    string $balance,
    float $amount,
    bool $valid
): void {
    $order = createPaymentRunOrder(OrderTypeEnum::Purchase, $balance);

    $payload = [
        'payment_run_type_enum' => 'money_transfer',
        'positions' => [
            [
                'orders' => [
                    ['order_id' => $order->getKey(), 'amount' => $amount],
                ],
            ],
        ],
    ];

    if ($valid) {
        expect(CreatePaymentRun::make($payload)->validate()->execute()->positions()->sole()->amount)
            ->toEqual(bcround((string) $amount, 2));

        return;
    }

    CreatePaymentRun::assertValidationErrors($payload, ['positions.0.orders.0.amount']);

    expect($order->paymentRuns()->exists())->toBeFalse();
})->with([
    'the open balance' => ['-500.00', -500, true],
    'part of the open balance' => ['-500.00', -200, true],
    'more than the open balance' => ['-500.00', -600, false],
    'an order without an open balance' => ['0.00', -100, false],
]);

test('a credit note row beyond its own open balance is rejected', function (): void {
    $invoice = createPaymentRunOrder(OrderTypeEnum::Purchase, '-1000.00');
    $creditNote = createPaymentRunOrder(OrderTypeEnum::PurchaseRefund, '200.00', [
        'contact_id' => $invoice->contact_id,
    ]);

    CreatePaymentRun::assertValidationErrors([
        'payment_run_type_enum' => 'money_transfer',
        'positions' => [
            [
                'orders' => [
                    ['order_id' => $invoice->getKey(), 'amount' => -1000],
                    ['order_id' => $creditNote->getKey(), 'amount' => 900],
                ],
            ],
        ],
    ], ['positions.0.orders.1.amount']);

    expect($invoice->paymentRuns()->exists())->toBeFalse();
});

test('documents of different contacts in one position are rejected', function (): void {
    $first = createPaymentRunOrder(OrderTypeEnum::Purchase, '-500.00');
    $second = createPaymentRunOrder(OrderTypeEnum::Purchase, '-300.00');

    CreatePaymentRun::assertValidationErrors([
        'payment_run_type_enum' => 'money_transfer',
        'positions' => [
            [
                'orders' => [
                    ['order_id' => $first->getKey(), 'amount' => -500],
                    ['order_id' => $second->getKey(), 'amount' => -300],
                ],
            ],
        ],
    ], ['positions.0.orders.1.order_id']);

    expect($first->paymentRuns()->exists())->toBeFalse();
});

test('an order already sitting in an open payment run is rejected', function (): void {
    $order = createPaymentRunOrder(OrderTypeEnum::Purchase, '-500.00');
    $payload = [
        'payment_run_type_enum' => 'money_transfer',
        'positions' => [
            [
                'orders' => [
                    ['order_id' => $order->getKey(), 'amount' => -500],
                ],
            ],
        ],
    ];

    CreatePaymentRun::make($payload)->validate()->execute();

    CreatePaymentRun::assertValidationErrors($payload, ['positions.0.orders.0.order_id']);

    expect($order->paymentRuns()->count())->toBe(1);
});

test('an order of an executed run is rejected until its payment is matched', function (string $state, bool $valid): void {
    $order = createPaymentRunOrder(OrderTypeEnum::Purchase, '-500.00');
    $other = createPaymentRunOrder(OrderTypeEnum::Purchase, '-500.00');
    $payload = fn (Order $order): array => [
        'payment_run_type_enum' => 'money_transfer',
        'positions' => [
            [
                'orders' => [
                    ['order_id' => $order->getKey(), 'amount' => -500],
                ],
            ],
        ],
    ];

    $run = CreatePaymentRun::make($payload($order))->validate()->execute();
    UpdatePaymentRun::make(['id' => $run->getKey(), 'state' => 'successful'])->validate()->execute();
    $run->orders()->newPivotQuery()->update(['success' => true]);
    CreatePaymentRun::make($payload($other))->validate()->execute();

    if ($state !== InPayment::class) {
        Order::query()->whereKey($order->getKey())->update(['payment_state' => $state::$name]);
    }

    if ($valid) {
        expect(CreatePaymentRun::make($payload($order))->validate()->execute()->positions()->count())->toBe(1);

        return;
    }

    CreatePaymentRun::assertValidationErrors($payload($order), ['positions.0.orders.0.order_id']);

    expect($order->paymentRuns()->count())->toBe(1);
})->with([
    'payment not matched yet' => [InPayment::class, false],
    'partly paid with balance left' => [PartialPaid::class, true],
]);

test('create payment run refuses orders of different tenants or currencies', function (string $attribute): void {
    [, $order] = createOrderForPaymentRun($this);
    [, $otherOrder] = createOrderForPaymentRun($this);
    $otherOrder->currency_id = $order->currency_id;
    $data = [
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100],
            ['order_id' => $otherOrder->getKey(), 'amount' => -100],
        ],
    ];

    if ($attribute === 'tenant_id') {
        $otherOrder->tenant_id = Tenant::factory()->create()->getKey();
    } else {
        $otherOrder->currency_id = Currency::factory()->create()->getKey();
    }

    $otherOrder->saveQuietly();

    CreatePaymentRun::assertValidationErrors($data, ['orders']);
})->with(['tenant_id', 'currency_id']);

test('create payment run refuses an order that is already in a payment run', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);
    $data = [
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ];

    CreatePaymentRun::make($data)->validate()->execute();

    CreatePaymentRun::assertValidationErrors($data, 'positions.0.orders.0.order_id');
});

test('create payment run refuses an order listed twice', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    CreatePaymentRun::assertValidationErrors([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -50.00],
            ['order_id' => $order->getKey(), 'amount' => -50.00],
        ],
    ], 'positions.1.orders.0.order_id');
});

test('create payment run refuses an order without invoice number', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);
    $order->update(['invoice_number' => null]);

    CreatePaymentRun::assertValidationErrors([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => -100.00],
        ],
    ], 'positions.0.orders.0.order_id');
});

test('create payment run refuses an amount beyond the open balance', function (string $amount): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    CreatePaymentRun::assertValidationErrors([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => $amount],
        ],
    ], 'positions.0.orders.0.amount');
})->with([
    'above the balance' => ['-100.01'],
    'opposite sign' => ['50.00'],
]);

test('create payment run accepts the rounded open balance', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    Order::query()
        ->whereKey($order->getKey())
        ->update(['balance' => '-99.9950000000']);

    $paymentRun = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => '-100.00'],
        ],
    ])
        ->validate()
        ->execute();

    expect($paymentRun->orders()->whereKey($order->getKey())->exists())->toBeTrue();
});
