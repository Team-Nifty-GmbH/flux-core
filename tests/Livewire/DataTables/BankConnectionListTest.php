<?php

use FluxErp\Livewire\DataTables\BankConnectionList;
use FluxErp\Models\BankConnection;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(BankConnectionList::class)
        ->assertOk();
});

test('shows the tenants of a bank connection', function (): void {
    $bankConnection = BankConnection::factory()
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create();

    $rows = Livewire::test(BankConnectionList::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting()['data'];

    $row = collect($rows)->firstWhere('id', $bankConnection->getKey());

    expect($row['tenants.name'])->toContain($this->dbTenant->name);
});
