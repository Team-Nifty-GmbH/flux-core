<?php

namespace FluxErp\Livewire\Forms;

use FluxErp\Actions\WageType\CreateWageType;
use FluxErp\Actions\WageType\DeleteWageType;
use FluxErp\Actions\WageType\UpdateWageType;
use FluxErp\Traits\Livewire\Form\SupportsAutoRender;
use Livewire\Attributes\Locked;

class WageTypeForm extends FluxForm
{
    use SupportsAutoRender;

    public ?string $code = null;

    #[Locked]
    public ?int $id = null;

    public bool $is_active = true;

    public bool $is_base_salary = false;

    public bool $is_hourly_wage = false;

    public ?string $name = null;

    protected function getActions(): array
    {
        return [
            'create' => CreateWageType::class,
            'update' => UpdateWageType::class,
            'delete' => DeleteWageType::class,
        ];
    }
}
