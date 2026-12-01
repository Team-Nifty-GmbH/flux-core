<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Models\ContactBankConnection;

class ContactBankConnectionList extends BaseDataTable
{
    public array $enabledCols = [
        'iban',
        'account_number',
        'bank_name',
        'bankCountry.name',
    ];

    protected string $model = ContactBankConnection::class;
}
