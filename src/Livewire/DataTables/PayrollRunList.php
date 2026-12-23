<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Models\PayrollRun;

class PayrollRunList extends BaseDataTable
{
    public array $enabledCols = [
        'period',
        'tenant.name',
        'state',
        'closed_at',
        'exported_at',
        'payroll_target',
    ];

    public bool $hasNoRedirect = true;

    protected string $model = PayrollRun::class;
}
