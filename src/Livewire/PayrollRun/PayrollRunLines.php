<?php

namespace FluxErp\Livewire\PayrollRun;

use FluxErp\Livewire\DataTables\PayrollRunLineList;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

class PayrollRunLines extends PayrollRunLineList
{
    #[Locked]
    public ?int $payrollRunId = null;

    protected function getBuilder(Builder $builder): Builder
    {
        return $builder->where('payroll_run_id', $this->payrollRunId)
            ->whereHas('payrollRun');
    }
}
