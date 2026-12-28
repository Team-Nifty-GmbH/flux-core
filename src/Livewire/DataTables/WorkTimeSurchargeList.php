<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Models\WorkTimeSurcharge;

class WorkTimeSurchargeList extends BaseDataTable
{
    public array $enabledCols = [
        'date',
        'employee.name',
        'work_time_surcharge_type.name',
        'work_time_surcharge_type.code',
        'minutes',
        'percentage',
        'is_tax_free',
    ];

    protected string $model = WorkTimeSurcharge::class;
}
