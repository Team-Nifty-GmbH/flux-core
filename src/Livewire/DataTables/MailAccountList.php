<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Models\MailAccount;

class MailAccountList extends BaseDataTable
{
    public array $enabledCols = [
        'name',
        'tenant.name',
    ];

    protected string $model = MailAccount::class;
}
