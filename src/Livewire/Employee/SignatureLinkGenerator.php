<?php

namespace FluxErp\Livewire\Employee;

use FluxErp\Contracts\OffersPrinting;
use FluxErp\Livewire\Support\SignatureLinkGenerator as BaseSignatureLinkGenerator;
use FluxErp\Models\Employee;
use FluxErp\Support\Auth\PermissionSet;
use Livewire\Attributes\Locked;

class SignatureLinkGenerator extends BaseSignatureLinkGenerator
{
    #[Locked]
    public int $modelId;

    protected string $modelType = Employee::class;

    protected function getModel(): OffersPrinting
    {
        abort_unless(
            PermissionSet::make()
                ->allows(route_to_permission('human-resources.employees.id', false)),
            403
        );

        return parent::getModel();
    }
}
