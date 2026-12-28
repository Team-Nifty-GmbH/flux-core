<?php

namespace FluxErp\Livewire\Forms;

use FluxErp\Actions\WorkTimeSurchargeType\CreateWorkTimeSurchargeType;
use FluxErp\Actions\WorkTimeSurchargeType\DeleteWorkTimeSurchargeType;
use FluxErp\Actions\WorkTimeSurchargeType\UpdateWorkTimeSurchargeType;
use FluxErp\Enums\SurchargeTypeEnum;
use FluxErp\Traits\Livewire\Form\SupportsAutoRender;
use Livewire\Attributes\Locked;

class WorkTimeSurchargeTypeForm extends FluxForm
{
    use SupportsAutoRender;

    public ?string $code = null;

    public ?int $day = null;

    #[Locked]
    public ?int $id = null;

    public bool $is_active = true;

    public bool $is_tax_free = false;

    public ?int $month = null;

    public ?string $name = null;

    public ?float $percentage = null;

    public ?string $surcharge_type_enum = SurchargeTypeEnum::Night;

    public ?string $time_from = null;

    public ?string $time_to = null;

    public function fill($values): void
    {
        parent::fill($values);

        // The database returns 20:00:00, the time input and the ruleset expect 20:00.
        $this->time_from = $this->time_from ? substr($this->time_from, 0, 5) : null;
        $this->time_to = $this->time_to ? substr($this->time_to, 0, 5) : null;
    }

    protected function getActions(): array
    {
        return [
            'create' => CreateWorkTimeSurchargeType::class,
            'update' => UpdateWorkTimeSurchargeType::class,
            'delete' => DeleteWorkTimeSurchargeType::class,
        ];
    }
}
