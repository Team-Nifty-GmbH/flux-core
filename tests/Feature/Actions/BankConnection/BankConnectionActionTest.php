<?php

use FluxErp\Actions\BankConnection\CreateBankConnection;
use FluxErp\Actions\BankConnection\DeleteBankConnection;
use FluxErp\Actions\BankConnection\UpdateBankConnection;
use FluxErp\Actions\Transaction\CreateTransaction;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Tenant;

test('create bank connection', function (): void {
    $conn = CreateBankConnection::make(['name' => 'Business Account'])
        ->validate()->execute();

    expect($conn)->toBeInstanceOf(BankConnection::class)
        ->name->toBe('Business Account');
});

test('create bank connection requires name', function (): void {
    CreateBankConnection::assertValidationErrors([], 'name');
});

test('update bank connection', function (): void {
    $conn = BankConnection::factory()->create();

    $updated = UpdateBankConnection::make([
        'id' => $conn->getKey(),
        'name' => 'Savings Account',
    ])->validate()->execute();

    expect($updated->name)->toBe('Savings Account');
});

test('delete bank connection', function (): void {
    $conn = BankConnection::factory()->create();

    expect(DeleteBankConnection::make(['id' => $conn->getKey()])
        ->validate()->execute())->toBeTrue();
});

test('create bank connection ignores foreign bank account fields', function (): void {
    $action = CreateBankConnection::make([
        'name' => 'Business Account',
        'account_number' => '123456789',
        'bank_code' => '026009593',
    ])->validate();

    expect($action->getData())
        ->not->toHaveKey('account_number')
        ->not->toHaveKey('bank_code')
        ->and($action->execute())->toBeInstanceOf(BankConnection::class);
});

test('update bank connection sets whether and where it is shown on documents', function (): void {
    $conn = BankConnection::factory()->create();

    $updated = UpdateBankConnection::make([
        'id' => $conn->getKey(),
        'is_shown_on_documents' => true,
        'sort_number' => 3,
    ])->validate()->execute();

    expect($updated->is_shown_on_documents)->toBeTrue()
        ->and($updated->sort_number)->toBe(3);
});

test('a cash book with bookings stays one and cannot be deleted', function (): void {
    $cashBook = BankConnection::factory()->create(['is_cash_book' => true]);
    CreateTransaction::make([
        'bank_connection_id' => $cashBook->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 50,
    ])->validate()->execute();

    UpdateBankConnection::assertValidationErrors(['id' => $cashBook->getKey(), 'is_cash_book' => false], 'is_cash_book');
    DeleteBankConnection::assertValidationErrors(['id' => $cashBook->getKey()], 'id');

    expect($cashBook->refresh()->is_cash_book)->toBeTrue();
});

test('an empty cash book can be switched back and deleted', function (): void {
    $connection = BankConnection::factory()->create();

    foreach ([true, false] as $isCashBook) {
        expect(UpdateBankConnection::make(['id' => $connection->getKey(), 'is_cash_book' => $isCashBook])
            ->validate()
            ->execute()
            ->is_cash_book)->toBe($isCashBook);
    }

    expect(DeleteBankConnection::make(['id' => $connection->getKey()])->validate()->execute())->toBeTrue();
});

test('the migration keeps only the first active real bank account of each tenant on documents', function (): void {
    $migration = require __DIR__ . '/../../../../database/migrations/2026_12_16_000001_add_is_shown_on_documents_to_bank_connections_table.php';
    $migration->down();

    $otherTenant = Tenant::factory()->create();

    $cashBook = BankConnection::factory()->create(['iban' => null, 'is_virtual' => true]);
    $closed = BankConnection::factory()->create(['is_active' => false]);
    $first = BankConnection::factory()->create();
    $second = BankConnection::factory()->create();
    $otherFirst = BankConnection::factory()->create();
    $unassigned = BankConnection::factory()->create();

    $cashBook->tenants()->attach($this->dbTenant->getKey());
    $closed->tenants()->attach($this->dbTenant->getKey());
    $first->tenants()->attach($this->dbTenant->getKey());
    $second->tenants()->attach($this->dbTenant->getKey());
    $otherFirst->tenants()->attach($otherTenant->getKey());

    $migration->up();

    expect($cashBook->refresh()->is_shown_on_documents)->toBeFalse()
        ->and($closed->refresh()->is_shown_on_documents)->toBeFalse()
        ->and($first->refresh()->is_shown_on_documents)->toBeTrue()
        ->and($second->refresh()->is_shown_on_documents)->toBeFalse()
        ->and($otherFirst->refresh()->is_shown_on_documents)->toBeTrue()
        ->and($unassigned->refresh()->is_shown_on_documents)->toBeFalse();
});
