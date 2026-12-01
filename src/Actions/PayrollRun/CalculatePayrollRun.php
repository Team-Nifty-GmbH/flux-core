<?php

namespace FluxErp\Actions\PayrollRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Enums\SalaryTypeEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\PayrollRun;
use FluxErp\Models\SalaryComponent;
use FluxErp\Models\WageType;
use FluxErp\Rulesets\PayrollRun\PayrollRunIdRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class CalculatePayrollRun extends FluxAction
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
                ->errorBag('calculatePayrollRun');
        }

        $start = $payrollRun->period->copy()->startOfMonth();
        $end = $payrollRun->period->copy()->endOfMonth();

        $payrollRun->lines()->delete();

        $baseSalaryWageType = resolve_static(WageType::class, 'query')
            ->where('is_active', true)
            ->where('is_base_salary', true)
            ->orderBy('id')
            ->first(['id', 'code']);
        $hourlyWageType = resolve_static(WageType::class, 'query')
            ->where('is_active', true)
            ->where('is_hourly_wage', true)
            ->orderBy('id')
            ->first(['id', 'code']);

        $payrollRun->employeeQuery()
            ->withSum(
                ['employeeDays' => fn (Builder $query) => $query
                    ->whereBetween('date', [$start->toDateString(), $end->toDateString()]),
                ],
                'actual_hours'
            )
            ->with('salaryComponents.wageType')
            ->orderBy('id')
            ->get()
            ->each(function (Employee $employee) use (
                $payrollRun,
                $start,
                $baseSalaryWageType,
                $hourlyWageType
            ): void {
                $quantity = null;
                $baseSalary = match ($employee->salary_type) {
                    SalaryTypeEnum::Hourly => is_null($employee->hourly_rate)
                        ? null
                        : bcmul(
                            $quantity = bcadd($employee->employee_days_sum_actual_hours ?? 0, 0),
                            $employee->hourly_rate
                        ),
                    SalaryTypeEnum::Annual => is_null($employee->base_salary)
                        ? null
                        : bcdiv($employee->base_salary, 12),
                    default => $employee->base_salary,
                };

                if (! is_null($baseSalary)) {
                    $wageType = $employee->salary_type === SalaryTypeEnum::Hourly
                        ? $hourlyWageType
                        : $baseSalaryWageType;

                    $payrollRun->lines()->create([
                        'employee_id' => $employee->getKey(),
                        'wage_type_id' => $wageType?->getKey(),
                        'wage_type_code' => $wageType?->code,
                        'label' => __('Base salary'),
                        'quantity' => $quantity,
                        'amount' => bcround($baseSalary, 2),
                        'is_base_salary' => true,
                    ]);
                }

                $employee->salaryComponents
                    ->sortBy('id')
                    ->each(function (SalaryComponent $salaryComponent) use (
                        $payrollRun,
                        $employee,
                        $start
                    ): void {
                        $amount = $salaryComponent->getAmountForMonth($start);

                        if (is_null($amount)) {
                            return;
                        }

                        $payrollRun->lines()->create([
                            'employee_id' => $employee->getKey(),
                            'salary_component_id' => $salaryComponent->getKey(),
                            'wage_type_id' => $salaryComponent->wage_type_id,
                            'wage_type_code' => $salaryComponent->wageType?->code,
                            'label' => $salaryComponent->name,
                            'amount' => bcround($amount, 2),
                        ]);
                    });
            });

        return $payrollRun->fresh();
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
                ->errorBag('calculatePayrollRun');
        }
    }
}
