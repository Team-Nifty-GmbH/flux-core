<?php

namespace FluxErp\Actions\PayrollRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Models\AbsenceRequest;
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
        /** @var PayrollRun $payrollRun */
        $payrollRun = resolve_static(PayrollRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->lockForUpdate()
            ->firstOrFail();

        if ($payrollRun->state === PayrollRunStateEnum::Closed) {
            throw ValidationException::withMessages([
                'id' => [__('The payroll run is closed.')],
            ])
                ->errorBag('closePayrollRun');
        }

        CalculatePayrollRun::make(['id' => $payrollRun->getKey()])
            ->validate()
            ->execute();

        if ($payrollRun->lines()
            ->whereNull('wage_type_id')
            ->where('is_base_salary', true)
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'id' => [__('Mark an active wage type for the base salary and the hourly wage before closing.')],
            ])
                ->errorBag('closePayrollRun');
        }

        $start = $payrollRun->period->copy()->startOfMonth();
        $end = $payrollRun->period->copy()->endOfMonth();

        resolve_static(AbsenceRequest::class, 'query')
            ->whereIn('employee_id', $payrollRun->employeeQuery()->select('id'))
            ->where('state', AbsenceRequestStateEnum::Approved)
            ->where('start_date', '<=', $end->toDateString())
            ->where('end_date', '>=', $start->toDateString())
            ->with(['employee', 'absenceType'])
            ->orderBy('id')
            ->get()
            ->each(function (AbsenceRequest $absenceRequest) use ($payrollRun, $start, $end): void {
                $dateFrom = $absenceRequest->start_date
                    ->max($start)
                    ->copy()
                    ->startOfDay();
                $dateTo = $absenceRequest->end_date
                    ->min($end)
                    ->copy()
                    ->startOfDay();

                $days = 0;
                $hours = 0;
                for ($date = $dateFrom->copy(); $date->lte($dateTo); $date->addDay()) {
                    if (! $absenceRequest->employee->getWorkTimeModel($date->copy())) {
                        throw ValidationException::withMessages([
                            'id' => [
                                __(
                                    ':employee has no work time model on :date, the absences can not be calculated.',
                                    [
                                        'employee' => $absenceRequest->employee->name,
                                        'date' => $date->toDateString(),
                                    ]
                                ),
                            ],
                        ])
                            ->errorBag('closePayrollRun');
                    }

                    $days = bcadd(
                        $days,
                        $absenceRequest->calculateWorkDaysAffected($date->copy(), false)
                    );
                    $hours = bcadd(
                        $hours,
                        $absenceRequest->calculateWorkHoursAffected($date->copy(), false)
                    );
                }

                if (bccomp($days, 0) === 0 && bccomp($hours, 0) === 0) {
                    return;
                }

                $payrollRun->absences()->create([
                    'absence_request_id' => $absenceRequest->getKey(),
                    'absence_type_id' => $absenceRequest->absence_type_id,
                    'employee_id' => $absenceRequest->employee_id,
                    'date_from' => $dateFrom->toDateString(),
                    'date_to' => $dateTo->toDateString(),
                    'days' => bcround($days, 2),
                    'hours' => bcround($hours, 2),
                ]);
            });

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
