<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Models\WorkTimeSurchargeType;

class WorkTimeSurchargeTypeList extends BaseDataTable
{
    public array $enabledCols = [
        'name',
        'code',
        'surcharge_type_enum',
        'percentage',
        'time_from',
        'time_to',
        'is_tax_free',
        'is_active',
    ];

    protected string $model = WorkTimeSurchargeType::class;
}
