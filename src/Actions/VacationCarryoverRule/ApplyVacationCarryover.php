<?php

namespace FluxErp\Actions\VacationCarryoverRule;

use Carbon\Carbon;
use FluxErp\Actions\FluxAction;
use FluxErp\Enums\EmployeeBalanceAdjustmentReasonEnum;
use FluxErp\Enums\EmployeeBalanceAdjustmentTypeEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeBalanceAdjustment;
use FluxErp\Models\VacationCarryoverRule;
use FluxErp\Rulesets\VacationCarryoverRule\ApplyVacationCarryoverRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Books the vacation carryover of the employees with an active carryover rule into the given year
 * (default: the current one) on 1 January, and the expiry of the carried over days not taken by the
 * expiry date of the rule. Runs repeatedly without booking twice: a carryover adjustment that
 * already exists on either date is kept.
 */
class ApplyVacationCarryover extends FluxAction
{
    public static function models(): array
    {
        return [EmployeeBalanceAdjustment::class];
    }

    protected function getRulesets(): string|array
    {
        return ApplyVacationCarryoverRuleset::class;
    }

    public function performAction(): Collection
    {
        $today = today(config('flux.display_timezone') ?? config('app.timezone'));
        $yearStart = Carbon::create($this->getData('year') ?? $today->year);
        $adjustments = collect();

        resolve_static(Employee::class, 'query')
            ->whereHas('vacationCarryOverRule', fn (Builder $query) => $query->where('is_active', true))
            ->employed($yearStart)
            ->with('vacationCarryOverRule')
            ->each(function (Employee $employee) use ($today, $yearStart, $adjustments): void {
                $carryover = $this->bookedCarryover($employee, $yearStart);

                if (is_null($carryover)) {
                    $carryover = $this->carryoverAmount($employee, $yearStart);

                    if (bccomp($carryover, 0) !== 0) {
                        $adjustments->push($this->book($employee, $carryover, $yearStart));
                    }
                }

                $expiresAt = $this->expiresAt($employee->vacationCarryOverRule, $yearStart);
                if (! $expiresAt
                    || $today->lt($expiresAt)
                    || bccomp($carryover, 0) !== 1
                    || ! is_null($this->bookedCarryover($employee, $expiresAt))
                ) {
                    return;
                }

                // Vacation taken until the expiry date uses up the carried over days first
                $forfeited = bcsub(
                    $carryover,
                    $employee->getUsedVacationDays($yearStart, $expiresAt->copy()->subDay())
                );

                if (bccomp($forfeited, 0) === 1) {
                    $adjustments->push($this->book($employee, bcmul($forfeited, -1), $expiresAt));
                }
            });

        return $adjustments;
    }

    protected function book(Employee $employee, string $amount, Carbon $date): EmployeeBalanceAdjustment
    {
        $adjustment = app(EmployeeBalanceAdjustment::class, [
            'attributes' => [
                'employee_id' => $employee->getKey(),
                'type' => EmployeeBalanceAdjustmentTypeEnum::VacationCarryover,
                'reason' => EmployeeBalanceAdjustmentReasonEnum::Carryover,
                'amount' => $amount,
                'effective_date' => $date,
            ],
        ]);
        $adjustment->save();

        return $adjustment;
    }

    protected function bookedCarryover(Employee $employee, Carbon $date): ?string
    {
        $query = $employee->employeeBalanceAdjustments()
            ->where('type', EmployeeBalanceAdjustmentTypeEnum::VacationCarryover)
            ->whereDate('effective_date', $date);

        return $query->exists() ? $query->sum('amount') : null;
    }

    protected function carryoverAmount(Employee $employee, Carbon $yearStart): string
    {
        $remaining = $employee->getVacationDaysBalance($yearStart->copy()->subDay());
        $maxDays = $employee->vacationCarryOverRule->max_days;

        // An overdrawn balance is always carried over in full, remaining days up to the maximum
        if (! is_null($maxDays) && bccomp($remaining, $maxDays) === 1) {
            return $maxDays;
        }

        return $remaining;
    }

    protected function expiresAt(VacationCarryoverRule $rule, Carbon $yearStart): ?Carbon
    {
        if (! $rule->expires_at_month || ! $rule->expires_at_day) {
            return null;
        }

        // The carried over days are valid until the end of the expiry day
        return $yearStart->copy()
            ->month($rule->expires_at_month)
            ->day($rule->expires_at_day)
            ->addDay();
    }
}
