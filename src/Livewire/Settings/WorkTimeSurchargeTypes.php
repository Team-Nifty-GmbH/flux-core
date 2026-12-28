<?php

namespace FluxErp\Livewire\Settings;

use FluxErp\Livewire\DataTables\WorkTimeSurchargeTypeList;
use FluxErp\Livewire\Forms\WorkTimeSurchargeTypeForm;
use FluxErp\Support\Livewire\Attributes\DataTableForm;
use FluxErp\Traits\Livewire\DataTable\DataTableHasFormEdit;

class WorkTimeSurchargeTypes extends WorkTimeSurchargeTypeList
{
    use DataTableHasFormEdit;

    #[DataTableForm]
    public WorkTimeSurchargeTypeForm $workTimeSurchargeTypeForm;

    protected ?string $includeBefore = 'flux::livewire.settings.work-time-surcharge-types';
}
