<?php

namespace FluxErp\Actions\PayrollRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Models\PayrollRun;
use FluxErp\Rulesets\PayrollRun\CreatePayrollRunRuleset;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class CreatePayrollRun extends FluxAction
{
    public static function models(): array
    {
        return [PayrollRun::class];
    }

    protected function getRulesets(): string|array
    {
        return CreatePayrollRunRuleset::class;
    }

    public function performAction(): PayrollRun
    {
        $payrollRun = app(PayrollRun::class, [
            'attributes' => array_merge(
                $this->getData(),
                ['state' => PayrollRunStateEnum::Open]
            ),
        ]);

        try {
            $payrollRun->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'period' => [__('A payroll run for this period already exists.')],
            ])
                ->errorBag('createPayrollRun');
        }

        return CalculatePayrollRun::make(['id' => $payrollRun->getKey()])
            ->validate()
            ->execute();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->data['period'] = Carbon::parse($this->getData('period'))
            ->startOfMonth()
            ->toDateString();

        if (resolve_static(PayrollRun::class, 'query')
            ->where('tenant_id', $this->getData('tenant_id'))
            ->where('period', $this->getData('period'))
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'period' => [__('A payroll run for this period already exists.')],
            ])
                ->errorBag('createPayrollRun');
        }
    }
}
