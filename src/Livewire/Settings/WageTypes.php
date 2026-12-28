<?php

namespace FluxErp\Livewire\Settings;

use FluxErp\Livewire\DataTables\WageTypeList;
use FluxErp\Livewire\Forms\WageTypeForm;
use FluxErp\Support\Livewire\Attributes\DataTableForm;
use FluxErp\Traits\Livewire\DataTable\DataTableHasFormEdit;

class WageTypes extends WageTypeList
{
    use DataTableHasFormEdit;

    #[DataTableForm]
    public WageTypeForm $wageTypeForm;

    protected ?string $includeBefore = 'flux::livewire.settings.wage-types';
}
