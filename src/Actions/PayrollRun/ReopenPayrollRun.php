<?php

namespace FluxErp\Actions\PayrollRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Models\PayrollRun;
use FluxErp\Rulesets\PayrollRun\PayrollRunIdRuleset;
use Illuminate\Validation\ValidationException;

class ReopenPayrollRun extends FluxAction
{
    public static function models(): array
    {
        return [PayrollRun::class];
    }

    protected function getRulesets(): string|array
    {
        return PayrollRunIdRuleset::class;
    }

    public function performAction(): PayrollRun
    {
        /** @var PayrollRun $payrollRun */
        $payrollRun = resolve_static(PayrollRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->lockForUpdate()
            ->firstOrFail();

        $this->ensureReopenable($payrollRun);

        $payrollRun->absences()->delete();
        $payrollRun->fill([
            'state' => PayrollRunStateEnum::Open,
            'closed_at' => null,
            'closed_by_id' => null,
        ]);
        $payrollRun->save();

        return $payrollRun->withoutRelations()->fresh();
    }

    protected function ensureReopenable(PayrollRun $payrollRun): void
    {
        if ($payrollRun->state !== PayrollRunStateEnum::Closed || ! is_null($payrollRun->exported_at)) {
            throw ValidationException::withMessages([
                'id' => ['Only a closed payroll run that has not been exported can be reopened.'],
            ])
                ->errorBag('reopenPayrollRun');
        }
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->ensureReopenable(
            resolve_static(PayrollRun::class, 'query')
                ->whereKey($this->getData('id'))
                ->firstOrFail()
        );
    }
}
