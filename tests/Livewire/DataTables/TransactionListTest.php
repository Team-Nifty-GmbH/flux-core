<?php

use FluxErp\Livewire\DataTables\TransactionList;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Transaction;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(TransactionList::class)
        ->assertOk();
});

test('shows the tenant of the bank connection', function (): void {
    $bankConnection = BankConnection::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create();
    $transaction = Transaction::factory()->create([
        'bank_connection_id' => $bankConnection->getKey(),
    ]);

    $rows = Livewire::test(TransactionList::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting()['data'];

    $row = collect($rows)->firstWhere('id', $transaction->getKey());

    expect($row['bank_connection.tenants.name'])->toContain($this->dbTenant->name);
});
