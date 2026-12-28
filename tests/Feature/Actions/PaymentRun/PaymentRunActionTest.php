<?php

use FluxErp\Actions\PaymentRun\CreatePaymentRun;
use FluxErp\Actions\PaymentRun\DeletePaymentRun;
use FluxErp\Actions\PaymentRun\ExportForeignTransferFile;
use FluxErp\Actions\PaymentRun\UpdatePaymentRun;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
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
use FluxErp\States\PaymentRun\Discarded;
use FluxErp\States\PaymentRun\Open as PaymentRunOpen;
use FluxErp\States\PaymentRun\Pending;
use FluxErp\States\PaymentRun\Successful;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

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
        'total_gross_price' => 100,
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
        'total_gross_price' => 100,
    ]);

    $run = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'iban' => 'DE89370400440532013000',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => 100.00],
        ],
    ])->validate()->execute();

    expect($run)->bank_connection_id->toBe($bankConnection->getKey());
});

test('create payment run requires orders and payment_run_type_enum', function (): void {
    CreatePaymentRun::assertValidationErrors([], ['orders', 'payment_run_type_enum']);
});

test('create payment run rejects an amount in exponent notation', function (): void {
    [, $order] = createOrderForPaymentRun($this);

    CreatePaymentRun::assertValidationErrors([
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => '1e3'],
        ],
    ], ['orders.0.amount']);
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
        'total_gross_price' => 100,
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
            ['order_id' => $order->getKey(), 'amount' => 100.00],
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
            ['order_id' => $order->getKey(), 'amount' => 100.00],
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
            ['order_id' => $order->getKey(), 'amount' => 100.00],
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
            ['order_id' => $order->getKey(), 'amount' => 100.00],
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
            ['order_id' => $order->getKey(), 'amount' => 100.00],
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
            ['order_id' => $order->getKey(), 'amount' => 100.00],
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
            ['order_id' => $order->getKey(), 'amount' => 100.00],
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
            ['order_id' => $order->getKey(), 'amount' => 100.00],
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

test('first export sets exported_at, moves the run to pending and returns the file', function (): void {
    $paymentRun = makeForeignTransferRun();

    $xml = ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])
        ->validate()
        ->execute();

    $paymentRun->refresh();

    expect($xml)->toContain('<CstmrCdtTrfInitn>')
        ->and($paymentRun->exported_at)->not->toBeNull()
        ->and($paymentRun->state)->toBeInstanceOf(Pending::class)
        ->and($paymentRun->orders()->first()->payment_state)->toBeInstanceOf(InPayment::class);
});

test('second export returns the identical file and keeps exported_at', function (): void {
    $paymentRun = makeForeignTransferRun();

    $first = ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute();
    $exportedAt = $paymentRun->refresh()->exported_at;

    $this->travel(2)->hours();

    $second = ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute();

    expect($second)->toBe($first)
        ->and($paymentRun->refresh()->exported_at->toIso8601String())->toBe($exportedAt->toIso8601String())
        ->and($paymentRun->state)->toBeInstanceOf(Pending::class);
});

test('the stored export file is not written to the activity log', function (): void {
    $paymentRun = makeForeignTransferRun();

    ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute();

    $changes = Activity::query()
        ->where('subject_type', $paymentRun->getMorphClass())
        ->where('subject_id', $paymentRun->getKey())
        ->get()
        ->map(fn (Activity $activity): array => array_keys(data_get($activity->attribute_changes, 'attributes') ?? []))
        ->flatten();

    expect($changes)->toContain('exported_at')
        ->not->toContain('export_file');
});

test('a first export is refused unless the run is open', function (): void {
    $paymentRun = makeForeignTransferRun();
    PaymentRun::query()->whereKey($paymentRun->getKey())->update(['state' => Discarded::$name]);

    expect(fn () => ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class);

    expect($paymentRun->refresh()->exported_at)->toBeNull()
        ->and($paymentRun->export_file)->toBeNull();
});

test('export refuses a run that is not a foreign transfer', function (): void {
    $paymentRun = makeForeignTransferRun();
    $paymentRun->update(['payment_run_type_enum' => 'money_transfer']);

    ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute();
})->throws(ValidationException::class);

test('export with incomplete bank data fails validation and leaves the run untouched', function (): void {
    $paymentRun = makeForeignTransferRun();
    $paymentRun->orders()->first()->update(['account_number' => null]);

    expect(fn () => ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class);

    $paymentRun->refresh();

    expect($paymentRun->exported_at)->toBeNull()
        ->and($paymentRun->state)->toBeInstanceOf(PaymentRunOpen::class);
});

test('a pending foreign transfer run can be marked as executed', function (): void {
    $paymentRun = makeForeignTransferRun();
    ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute();

    UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'successful'])->validate()->execute();

    expect($paymentRun->refresh()->state)->toBeInstanceOf(Successful::class);
});

test('later downloads return the stored file even when the bank details change', function (): void {
    $paymentRun = makeForeignTransferRun();
    $order = $paymentRun->orders()->first();
    $bankConnection = ContactBankConnection::factory()->create([
        'contact_id' => $order->contact_id,
        'iban' => null,
        'account_number' => '123456789',
        'bank_code' => '021000021',
        'bank_country_id' => $order->bank_country_id,
        'bic' => 'CHASUS33',
        'account_holder' => 'Jane Doe',
    ]);
    $order->update([
        'contact_bank_connection_id' => $bankConnection->getKey(),
        'account_number' => null,
        'bank_code' => null,
        'bank_country_id' => null,
    ]);

    $first = ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute();

    $bankConnection->update(['account_number' => '987654321']);

    $second = ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute();

    expect($second)->toBe($first)
        ->and($second)->not->toContain('987654321')
        ->and($paymentRun->refresh()->export_file)->toBe($first)
        ->and($paymentRun->toArray())->not->toHaveKey('export_file');
});

test('run fields cannot change after export, state can', function (string $field, mixed $value): void {
    $paymentRun = makeForeignTransferRun();
    ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute();

    expect(fn () => UpdatePaymentRun::make(['id' => $paymentRun->getKey(), $field => $value])->validate())
        ->toThrow(ValidationException::class);

    UpdatePaymentRun::make(['id' => $paymentRun->getKey(), 'state' => 'discarded'])->validate()->execute();

    expect($paymentRun->refresh()->state)->toBeInstanceOf(Discarded::class);
})->with([
    'bank connection' => fn () => ['bank_connection_id', BankConnection::factory()->create()->getKey()],
    'execution date' => ['instructed_execution_date', '2030-01-01'],
    'instant payment' => ['is_instant_payment', true],
    'mandate type' => ['sepa_mandate_type_enum', 'B2B'],
]);

test('resending unchanged run fields after export is allowed', function (): void {
    $paymentRun = makeForeignTransferRun();
    ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute();
    $paymentRun->refresh();

    UpdatePaymentRun::make([
        'id' => $paymentRun->getKey(),
        'bank_connection_id' => $paymentRun->bank_connection_id,
        'instructed_execution_date' => $paymentRun->instructed_execution_date->toDateString(),
        'is_instant_payment' => (bool) $paymentRun->is_instant_payment,
    ])->validate()->execute();

    expect($paymentRun->refresh()->exported_at)->not->toBeNull();
});

test('an exported payment run cannot be deleted', function (): void {
    $paymentRun = makeForeignTransferRun();
    ExportForeignTransferFile::make(['id' => $paymentRun->getKey()])->validate()->execute();

    expect(fn () => DeletePaymentRun::make(['id' => $paymentRun->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class);

    expect(PaymentRun::query()->whereKey($paymentRun->getKey())->exists())->toBeTrue();
});

test('the AWV hint starts strictly above 50,000', function (string $amount, bool $expected): void {
    expect(PaymentRun::exceedsAwvThreshold($amount))->toBe($expected);
})->with([
    ['50000.00', false],
    ['50000.01', true],
    ['-50000.01', true],
    ['-50000.00', false],
]);

test('create payment run refuses orders of different tenants or currencies', function (string $attribute): void {
    [, $order] = createOrderForPaymentRun($this);
    [, $otherOrder] = createOrderForPaymentRun($this);
    $otherOrder->currency_id = $order->currency_id;
    $data = [
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => 100],
            ['order_id' => $otherOrder->getKey(), 'amount' => 100],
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
            ['order_id' => $order->getKey(), 'amount' => 100.00],
        ],
    ];

    CreatePaymentRun::make($data)->validate()->execute();

    CreatePaymentRun::assertValidationErrors($data, 'orders.0.order_id');
});

test('create payment run refuses an order listed twice', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    CreatePaymentRun::assertValidationErrors([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => 50.00],
            ['order_id' => $order->getKey(), 'amount' => 50.00],
        ],
    ], 'orders.1.order_id');
});

test('create payment run refuses an order without invoice number', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);
    $order->update(['invoice_number' => null]);

    CreatePaymentRun::assertValidationErrors([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => 100.00],
        ],
    ], 'orders.0.order_id');
});

test('create payment run refuses an amount beyond the open balance', function (string $amount): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    CreatePaymentRun::assertValidationErrors([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => $amount],
        ],
    ], 'orders.0.amount');
})->with([
    'above the balance' => ['100.01'],
    'opposite sign' => ['-50.00'],
]);

test('create payment run accepts the rounded open balance', function (): void {
    [$bankConnection, $order] = createOrderForPaymentRun($this);

    Order::query()
        ->whereKey($order->getKey())
        ->update(['balance' => '99.9950000000']);

    $paymentRun = CreatePaymentRun::make([
        'bank_connection_id' => $bankConnection->getKey(),
        'payment_run_type_enum' => 'money_transfer',
        'orders' => [
            ['order_id' => $order->getKey(), 'amount' => '100.00'],
        ],
    ])
        ->validate()
        ->execute();

    expect($paymentRun->orders()->whereKey($order->getKey())->exists())->toBeTrue();
});
