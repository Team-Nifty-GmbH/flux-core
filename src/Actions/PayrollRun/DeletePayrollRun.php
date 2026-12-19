<?php

namespace FluxErp\Actions\PayrollRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Models\PayrollRun;
use FluxErp\Rulesets\PayrollRun\PayrollRunIdRuleset;
use Illuminate\Validation\ValidationException;

class DeletePayrollRun extends FluxAction
{
    public static function models(): array
    {
        return [PayrollRun::class];
    }

    protected function getRulesets(): string|array
    {
        return PayrollRunIdRuleset::class;
    }

    public function performAction(): ?bool
    {
        $payrollRun = resolve_static(PayrollRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->lockForUpdate()
            ->firstOrFail();

        if ($payrollRun->state === PayrollRunStateEnum::Closed) {
            throw ValidationException::withMessages([
                'id' => [__('The payroll run is closed.')],
            ])
                ->errorBag('deletePayrollRun');
        }

        return $payrollRun->delete();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (resolve_static(PayrollRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->where('state', PayrollRunStateEnum::Closed)
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'id' => [__('The payroll run is closed.')],
            ])
                ->errorBag('deletePayrollRun');
        }
    }
}
