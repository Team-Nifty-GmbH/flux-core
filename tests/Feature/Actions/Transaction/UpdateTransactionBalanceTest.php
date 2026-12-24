<?php

use FluxErp\Actions\LedgerAccountTransaction\CreateLedgerAccountTransaction;
use FluxErp\Actions\Transaction\CreateTransaction;
use FluxErp\Actions\Transaction\UpdateTransaction;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Transaction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('update transaction recalculates the balance when the amount changes', function (): void {
    $transaction = CreateTransaction::make([
        'bank_connection_id' => BankConnection::factory()->create()->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 100,
    ])->validate()->execute();

    CreateLedgerAccountTransaction::make([
        'ledger_account_id' => LedgerAccount::factory()
            ->create([
                'tenant_id' => $this->dbTenant->getKey(),
                'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
            ])
            ->getKey(),
        'transaction_id' => $transaction->getKey(),
        'amount' => 80,
        'is_accepted' => true,
    ])->validate()->execute();

    expect(bccomp($transaction->refresh()->balance, 20))->toBe(0);

    UpdateTransaction::make([
        'id' => $transaction->getKey(),
        'amount' => 80,
    ])->validate()->execute();

    expect(bccomp($transaction->refresh()->balance, 0))->toBe(0);
});

test('update transaction keeps the balance when the amount stays the same', function (): void {
    $transaction = CreateTransaction::make([
        'bank_connection_id' => BankConnection::factory()->create()->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 100,
    ])->validate()->execute();

    Transaction::query()->whereKey($transaction->getKey())->update(['balance' => 42]);

    UpdateTransaction::make([
        'id' => $transaction->getKey(),
        'amount' => 100.0,
        'purpose' => 'Invoice payment',
    ])->validate()->execute();

    expect(bccomp($transaction->refresh()->balance, 42))->toBe(0);
});

test('update transaction recalculates the credit account balance when the amount changes', function (): void {
    $creditAccount = ContactBankConnection::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'is_credit_account' => true,
    ]);

    $transaction = CreateTransaction::make([
        'contact_bank_connection_id' => $creditAccount->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 50,
    ])->validate()->execute();

    expect(bccomp($creditAccount->refresh()->balance, 50))->toBe(0);

    UpdateTransaction::make([
        'id' => $transaction->getKey(),
        'amount' => 30,
    ])->validate()->execute();

    expect(bccomp($creditAccount->refresh()->balance, 30))->toBe(0)
        ->and(bccomp($transaction->refresh()->balance, 0))->toBe(0);
});

test('update transaction locks the credit account before it writes the booking', function (): void {
    $creditAccount = ContactBankConnection::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'is_credit_account' => true,
    ]);

    $transaction = CreateTransaction::make([
        'contact_bank_connection_id' => $creditAccount->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 50,
    ])->validate()->execute();

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = Str::lower($query->sql);
    });

    UpdateTransaction::make([
        'id' => $transaction->getKey(),
        'amount' => 30,
    ])->validate()->execute();

    $lock = array_search(
        Arr::first($queries, fn (string $sql): bool => Str::contains($sql, 'from `contact_bank_connections`')
            && Str::contains($sql, 'for update')),
        $queries
    );
    $write = array_search(
        Arr::first($queries, fn (string $sql): bool => Str::startsWith($sql, 'update `transactions`')),
        $queries
    );

    expect($lock)->not->toBeFalse()
        ->and($write)->not->toBeFalse()
        ->and($lock)->toBeLessThan($write);
});

test('update transaction changes a booking whose credit account was deleted', function (): void {
    $creditAccount = ContactBankConnection::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'is_credit_account' => true,
    ]);

    $transaction = CreateTransaction::make([
        'contact_bank_connection_id' => $creditAccount->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 50,
    ])->validate()->execute();

    $creditAccount->delete();

    UpdateTransaction::make([
        'id' => $transaction->getKey(),
        'amount' => 30,
    ])->validate()->execute();

    expect(bccomp($transaction->refresh()->getRawOriginal('amount'), 30))->toBe(0)
        ->and(bccomp($creditAccount->refresh()->balance, 50))->toBe(0);
});

test('update transaction changes a booking whose account is no credit account anymore', function (): void {
    $creditAccount = ContactBankConnection::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'is_credit_account' => true,
    ]);

    $transaction = CreateTransaction::make([
        'contact_bank_connection_id' => $creditAccount->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 50,
    ])->validate()->execute();

    ContactBankConnection::query()->whereKey($creditAccount->getKey())->update(['is_credit_account' => false]);

    UpdateTransaction::make([
        'id' => $transaction->getKey(),
        'amount' => 30,
    ])->validate()->execute();

    expect(bccomp($transaction->refresh()->getRawOriginal('amount'), 30))->toBe(0);
});

test('update transaction compares amounts with more decimals than a float prints', function (): void {
    $creditAccount = ContactBankConnection::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'is_credit_account' => true,
    ]);

    $transaction = CreateTransaction::make([
        'contact_bank_connection_id' => $creditAccount->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 50,
    ])->validate()->execute();

    UpdateTransaction::make([
        'id' => $transaction->getKey(),
        'amount' => '0.00001',
    ])->validate()->execute();

    expect(bccomp($transaction->refresh()->getRawOriginal('amount'), '0.00001', 9))->toBe(0)
        ->and(bccomp($creditAccount->refresh()->getRawOriginal('balance'), '0.00001', 9))->toBe(0);
});
