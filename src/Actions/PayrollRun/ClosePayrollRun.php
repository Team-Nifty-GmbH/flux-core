<?php

namespace FluxErp\Actions\PayrollRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Models\PayrollRun;
use FluxErp\Models\User;
use FluxErp\Rulesets\PayrollRun\PayrollRunIdRuleset;
use Illuminate\Validation\ValidationException;

class ClosePayrollRun extends FluxAction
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
        $payrollRun = resolve_static(PayrollRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->firstOrFail();

        $user = auth()->user();
        $payrollRun->fill([
            'state' => PayrollRunStateEnum::Closed,
            'closed_at' => now(),
            'closed_by_id' => $user instanceof User ? $user->getKey() : null,
        ]);
        $payrollRun->save();

        return $payrollRun->withoutRelations()->fresh();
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
                ->errorBag('closePayrollRun');
        }
    }
}
