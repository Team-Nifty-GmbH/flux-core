<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Models\PayrollRunLine;

class PayrollRunLineList extends BaseDataTable
{
    public array $enabledCols = [
        'employee.name',
        'label',
        'wage_type_code',
        'quantity',
        'amount',
    ];

    public array $formatters = [
        'amount' => 'money',
    ];

    protected string $model = PayrollRunLine::class;
}
