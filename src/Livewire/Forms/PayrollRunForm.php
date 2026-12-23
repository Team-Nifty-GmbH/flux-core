<?php

namespace FluxErp\Livewire\Forms;

use FluxErp\Actions\PayrollRun\CreatePayrollRun;
use FluxErp\Actions\PayrollRun\DeletePayrollRun;
use FluxErp\Traits\Livewire\Form\SupportsAutoRender;
use Livewire\Attributes\Locked;

class PayrollRunForm extends FluxForm
{
    use SupportsAutoRender;

    #[Locked]
    public ?string $closed_at = null;

    #[Locked]
    public ?string $exported_at = null;

    #[Locked]
    public ?int $id = null;

    #[Locked]
    public ?string $payroll_target = null;

    public ?string $period = null;

    #[Locked]
    public ?string $state = null;

    public ?int $tenant_id = null;

    protected function getActions(): array
    {
        return [
            'create' => CreatePayrollRun::class,
            'delete' => DeletePayrollRun::class,
        ];
    }
}
