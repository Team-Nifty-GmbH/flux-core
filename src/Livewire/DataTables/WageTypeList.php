<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Models\WageType;

class WageTypeList extends BaseDataTable
{
    public array $enabledCols = [
        'name',
        'code',
        'is_active',
    ];

    protected string $model = WageType::class;
}
