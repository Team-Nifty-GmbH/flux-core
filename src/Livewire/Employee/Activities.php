<?php

namespace FluxErp\Livewire\Employee;

use FluxErp\Livewire\Support\Activities as BaseActivities;
use FluxErp\Models\Employee;

class Activities extends BaseActivities
{
    protected string $modelType = Employee::class;
}
