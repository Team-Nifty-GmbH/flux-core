<?php

use FluxErp\Actions\LedgerAccountTransaction\CreateLedgerAccountTransaction;
use FluxErp\Actions\LoanInstallmentTransaction\CreateLoanInstallmentTransaction;
use FluxErp\Actions\Transaction\CreateTransaction;
use FluxErp\Actions\Transaction\DeleteTransaction;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Loan;
use FluxErp\Models\Pivots\LedgerAccountTransaction;
use FluxErp\Models\Pivots\LoanInstallmentTransaction;
use FluxErp\Models\Transaction;

test('delete transaction removes its ledger account assignments', function (): void {
    $transaction = Transaction::factory()->create([
        'bank_connection_id' => BankConnection::factory()->create()->getKey(),
        'amount' => 203,
        'balance' => 203,
    ]);

    CreateLedgerAccountTransaction::make([
        'ledger_account_id' => LedgerAccount::factory()
            ->create([
                'tenant_id' => $this->dbTenant->getKey(),
                'ledger_account_type_enum' => LedgerAccountTypeEnum::Expense,
            ])
            ->getKey(),
        'transaction_id' => $transaction->getKey(),
        'amount' => 3,
        'is_accepted' => true,
    ])->validate()->execute();

    DeleteTransaction::make(['id' => $transaction->getKey()])->validate()->execute();

    expect(
        LedgerAccountTransaction::query()->where('transaction_id', $transaction->getKey())->exists()
    )->toBeFalse();
});

test('delete transaction removes its loan repayments and reopens the installment', function (): void {
    $contact = Contact::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create();
    $loan = Loan::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'contact_id' => $contact->getKey(),
        'ledger_account_id' => LedgerAccount::factory()
            ->create(['tenant_id' => $this->dbTenant->getKey()])
            ->getKey(),
        'amount' => 12000,
        'number_of_installments' => 2,
    ]);
    $installment = $loan->installments()->create([
        'sequence' => 1,
        'due_date' => now()->subMonth()->toDateString(),
        'principal_amount' => 6000,
        'interest_amount' => 60,
    ]);
    $loan->installments()->create([
        'sequence' => 2,
        'due_date' => now()->addMonth()->toDateString(),
        'principal_amount' => 6000,
        'interest_amount' => 30,
    ]);
    $transaction = Transaction::factory()->create([
        'bank_connection_id' => BankConnection::factory()->create()->getKey(),
        'amount' => -6060,
    ]);

    CreateLoanInstallmentTransaction::make([
        'loan_installment_id' => $installment->getKey(),
        'transaction_id' => $transaction->getKey(),
        'amount' => -6060,
        'is_accepted' => true,
    ])->validate()->execute();

    expect($loan->refresh()->remaining)->toEqual(6000);

    DeleteTransaction::make(['id' => $transaction->getKey()])->validate()->execute();

    expect(
        LoanInstallmentTransaction::query()->where('transaction_id', $transaction->getKey())->exists()
    )->toBeFalse()
        ->and($loan->refresh()->remaining)->toEqual(12000)
        ->and($installment->refresh()->is_paid)->toBeFalse();
});

test('delete transaction recalculates the credit account balance', function (): void {
    $creditAccount = ContactBankConnection::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'is_credit_account' => true,
    ]);

    $transactions = [];
    foreach ([50, 25] as $amount) {
        $transactions[] = CreateTransaction::make([
            'contact_bank_connection_id' => $creditAccount->getKey(),
            'value_date' => '2026-04-01',
            'booking_date' => '2026-04-01',
            'amount' => $amount,
        ])->validate()->execute();
    }

    expect(bccomp($creditAccount->refresh()->balance, 75))->toBe(0);

    DeleteTransaction::make(['id' => $transactions[1]->getKey()])->validate()->execute();

    expect(bccomp($creditAccount->refresh()->balance, 50))->toBe(0);
});
