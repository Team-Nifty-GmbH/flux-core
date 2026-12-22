<?php

use FluxErp\Models\BankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Loan;
use FluxErp\Models\LoanInstallment;
use FluxErp\Models\Pivots\LoanInstallmentTransaction;
use FluxErp\Models\Transaction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->loan = Loan::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'contact_id' => Contact::factory()->create()->getKey(),
        'ledger_account_id' => LedgerAccount::factory()
            ->create(['tenant_id' => $this->dbTenant->getKey()])
            ->getKey(),
        'amount' => 12000,
        'number_of_installments' => 2,
    ]);
    $this->first = $this->loan->installments()->create([
        'sequence' => 1,
        'due_date' => now()->subDays(2)->toDateString(),
        'principal_amount' => 6000,
        'interest_amount' => 60,
    ]);
    $this->second = $this->loan->installments()->create([
        'sequence' => 2,
        'due_date' => now()->addMonth()->toDateString(),
        'principal_amount' => 6000,
        'interest_amount' => 30,
    ]);
    $this->bankConnection = BankConnection::factory()->create();
});

function tx(float $amount): Transaction
{
    return Transaction::factory()->create([
        'bank_connection_id' => test()->bankConnection->getKey(),
        'amount' => $amount,
        'balance' => $amount,
        'is_ignored' => false,
    ]);
}

test('a chargeback alone never settles an installment', function (): void {
    LoanInstallmentTransaction::create([
        'loan_installment_id' => $this->first->getKey(),
        'transaction_id' => tx(6060)->getKey(),
        'amount' => 6060,
        'is_accepted' => true,
    ]);

    expect(
        LoanInstallment::query()->settled()->whereKey($this->first->getKey())->exists()
    )->toBeFalse()
        ->and($this->loan->refresh()->remaining)->toEqual(12000);
});

test('a partial repayment lowers the remaining principal after the interest', function (): void {
    LoanInstallmentTransaction::create([
        'loan_installment_id' => $this->first->getKey(),
        'transaction_id' => tx(-3060)->getKey(),
        'amount' => -3060,
        'is_accepted' => true,
    ]);

    expect($this->loan->refresh()->remaining)->toEqual(9000)
        ->and($this->loan->progress)->toEqual(0.25);
});

test('a partial repayment smaller than the interest leaves the principal open', function (): void {
    LoanInstallmentTransaction::create([
        'loan_installment_id' => $this->first->getKey(),
        'transaction_id' => tx(-40)->getKey(),
        'amount' => -40,
        'is_accepted' => true,
    ]);

    expect($this->loan->refresh()->remaining)->toEqual(12000);
});

test('a suggested partial repayment does not lower the remaining principal', function (): void {
    LoanInstallmentTransaction::create([
        'loan_installment_id' => $this->first->getKey(),
        'transaction_id' => tx(-3060)->getKey(),
        'amount' => -3060,
        'is_accepted' => false,
    ]);

    expect($this->loan->refresh()->remaining)->toEqual(12000);
});

test('un-accepting an assignment restores the transaction balance', function (): void {
    $transaction = tx(-6060);
    $pivot = LoanInstallmentTransaction::create([
        'loan_installment_id' => $this->first->getKey(),
        'transaction_id' => $transaction->getKey(),
        'amount' => -6060,
        'is_accepted' => true,
    ]);

    expect($transaction->refresh()->balance)->toEqual(0);

    $pivot->update(['is_accepted' => false]);

    expect($transaction->refresh()->balance)->toEqual(-6060)
        ->and($this->loan->refresh()->remaining)->toEqual(12000);
});

test('moving an assignment to another loan recalculates both loans', function (): void {
    $other = Loan::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'contact_id' => Contact::factory()->create()->getKey(),
        'ledger_account_id' => LedgerAccount::factory()
            ->create(['tenant_id' => $this->dbTenant->getKey()])
            ->getKey(),
        'amount' => 5000,
        'number_of_installments' => 1,
    ]);
    $otherInstallment = $other->installments()->create([
        'sequence' => 1,
        'due_date' => now()->toDateString(),
        'principal_amount' => 5000,
        'interest_amount' => 0,
    ]);

    $pivot = LoanInstallmentTransaction::create([
        'loan_installment_id' => $this->first->getKey(),
        'transaction_id' => tx(-6060)->getKey(),
        'amount' => -6060,
        'is_accepted' => true,
    ]);

    expect($this->loan->refresh()->remaining)->toEqual(6000);

    $pivot->update(['loan_installment_id' => $otherInstallment->getKey()]);

    expect($this->loan->refresh()->remaining)->toEqual(12000);
});

test('an overpaying transaction only covers what the installment needs', function (): void {
    $transaction = tx(-12090);

    LoanInstallmentTransaction::create([
        'loan_installment_id' => $this->first->getKey(),
        'transaction_id' => $transaction->getKey(),
        'amount' => -12090,
        'is_accepted' => true,
    ]);

    expect($this->loan->refresh()->remaining)->toEqual(6000);
});

test('the migration recalculates remaining and progress from the partial repayments', function (): void {
    LoanInstallmentTransaction::create([
        'loan_installment_id' => $this->first->getKey(),
        'transaction_id' => tx(-3060)->getKey(),
        'amount' => -3060,
        'is_accepted' => true,
    ]);
    DB::table('loans')
        ->where('id', $this->loan->getKey())
        ->update(['remaining' => 12000, 'progress' => 0]);

    (require __DIR__ . '/../../../database/migrations/2026_11_25_000001_recalculate_remaining_of_loans.php')->up();

    expect($this->loan->refresh()->remaining)->toEqual(9000)
        ->and($this->loan->progress)->toEqual(0.25);
});

test('the migration recalculates remaining on sqlite', function (): void {
    config(['database.connections.sqlite_migration' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]]);
    $defaultConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('sqlite_migration');

    try {
        Schema::create('loans', function (Blueprint $table): void {
            $table->id();
            $table->decimal('amount', 40, 10);
            $table->decimal('remaining', 40, 10)->nullable();
            $table->decimal('progress', 40, 10)->nullable();
        });
        Schema::create('loan_installments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('loan_id');
            $table->decimal('principal_amount', 40, 10);
            $table->decimal('interest_amount', 40, 10);
            $table->boolean('is_paid')->default(false);
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('loan_installment_transaction', function (Blueprint $table): void {
            $table->id('pivot_id');
            $table->unsignedBigInteger('loan_installment_id');
            $table->decimal('amount', 40, 10);
            $table->boolean('is_accepted')->default(false);
        });
        DB::table('loans')->insert(['id' => 1, 'amount' => 12000, 'remaining' => 12000, 'progress' => 0]);
        DB::table('loan_installments')->insert([
            ['id' => 1, 'loan_id' => 1, 'principal_amount' => 6000, 'interest_amount' => 60],
            ['id' => 2, 'loan_id' => 1, 'principal_amount' => 6000, 'interest_amount' => 30],
        ]);
        DB::table('loan_installment_transaction')->insert([
            ['loan_installment_id' => 1, 'amount' => -3060, 'is_accepted' => true],
            ['loan_installment_id' => 2, 'amount' => 500, 'is_accepted' => true],
        ]);

        (require __DIR__ . '/../../../database/migrations/2026_11_25_000001_recalculate_remaining_of_loans.php')->up();

        $loan = DB::table('loans')->where('id', 1)->first();
    } finally {
        DB::setDefaultConnection($defaultConnection);
    }

    expect(bccomp('9000', (string) $loan->remaining, 2))->toBe(0);
});

test('the migration writes is_paid from the accepted repayments', function (): void {
    $third = $this->loan->installments()->create([
        'sequence' => 3,
        'due_date' => now()->addMonths(2)->toDateString(),
        'principal_amount' => 1000,
        'interest_amount' => 0,
    ]);

    LoanInstallmentTransaction::create([
        'loan_installment_id' => $this->first->getKey(),
        'transaction_id' => tx(-6060)->getKey(),
        'amount' => -6060,
        'is_accepted' => true,
    ]);
    LoanInstallmentTransaction::create([
        'loan_installment_id' => $this->second->getKey(),
        'transaction_id' => tx(-3000)->getKey(),
        'amount' => -3000,
        'is_accepted' => true,
    ]);

    // The state the instances are in: covered but never marked, and marked by hand
    // although only part of it was repaid.
    DB::table('loan_installments')->where('id', $this->first->getKey())->update(['is_paid' => false]);
    DB::table('loan_installments')->where('id', $this->second->getKey())->update(['is_paid' => true]);
    // Marked paid by hand without any assignment: nothing to recompute from.
    DB::table('loan_installments')->where('id', $third->getKey())->update(['is_paid' => true]);

    $migration = require __DIR__ . '/../../../database/migrations/2026_12_15_000001_sync_is_paid_of_loan_installments.php';
    $migration->up();
    $migration->up();

    expect(DB::table('loan_installments')->where('id', $this->first->getKey())->value('is_paid'))->toBe(1)
        ->and(DB::table('loan_installments')->where('id', $this->second->getKey())->value('is_paid'))->toBe(0)
        ->and(DB::table('loan_installments')->where('id', $third->getKey())->value('is_paid'))->toBe(1)
        ->and($this->loan->refresh()->remaining)->toEqual(3030);
});

test('the is_paid migration runs on sqlite', function (): void {
    config(['database.connections.sqlite_migration' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]]);
    $defaultConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('sqlite_migration');

    try {
        Schema::create('loans', function (Blueprint $table): void {
            $table->id();
            $table->decimal('amount', 40, 10);
            $table->decimal('remaining', 40, 10)->nullable();
            $table->decimal('progress', 40, 10)->nullable();
        });
        Schema::create('loan_installments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('loan_id');
            $table->decimal('principal_amount', 40, 10);
            $table->decimal('interest_amount', 40, 10);
            $table->boolean('is_paid')->default(false);
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('loan_installment_transaction', function (Blueprint $table): void {
            $table->id('pivot_id');
            $table->unsignedBigInteger('loan_installment_id');
            $table->decimal('amount', 40, 10);
            $table->boolean('is_accepted')->default(false);
        });
        DB::table('loans')->insert(['id' => 1, 'amount' => 12000, 'remaining' => 12000, 'progress' => 0]);
        DB::table('loan_installments')->insert([
            ['id' => 1, 'loan_id' => 1, 'principal_amount' => 6000, 'interest_amount' => 60, 'is_paid' => false],
            ['id' => 2, 'loan_id' => 1, 'principal_amount' => 6000, 'interest_amount' => 30, 'is_paid' => true],
        ]);
        DB::table('loan_installment_transaction')->insert([
            ['loan_installment_id' => 1, 'amount' => -6060, 'is_accepted' => true],
            ['loan_installment_id' => 2, 'amount' => -3000, 'is_accepted' => true],
        ]);

        (require __DIR__ . '/../../../database/migrations/2026_12_15_000001_sync_is_paid_of_loan_installments.php')->up();

        $isPaid = DB::table('loan_installments')->orderBy('id')->pluck('is_paid')->map(fn ($value) => (bool) $value)->all();
        $loan = DB::table('loans')->where('id', 1)->first();
    } finally {
        DB::setDefaultConnection($defaultConnection);
    }

    expect($isPaid)->toBe([true, false])
        ->and(bccomp('3030', (string) $loan->remaining, 2))->toBe(0);
});
