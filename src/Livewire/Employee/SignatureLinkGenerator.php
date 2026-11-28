<?php

namespace FluxErp\Livewire\Employee;

use FluxErp\Livewire\Support\SignatureLinkGenerator as BaseSignatureLinkGenerator;
use FluxErp\Models\Employee;

class SignatureLinkGenerator extends BaseSignatureLinkGenerator
{
    protected string $modelType = Employee::class;
}
