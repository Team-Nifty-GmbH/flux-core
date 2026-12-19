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
use Illuminate\Support\Facades\Cache;

/**
 * Books the vacation carryover of the employees with an active carryover rule into the given year
 * (default: the current one) on 1 January, and the expiry of the carried over days not taken by the
 * expiry date of the rule. Runs repeatedly without booking twice: a carryover adjustment between the
 * start of the year and the expiry (also one booked by hand or deleted) counts as the carryover.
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
        $adjustments = collect();

        Cache::lock('apply-vacation-carryover', 600)->get(function () use ($adjustments): void {
            // A date in the display timezone, compared with dates that are stored without a time
            $today = Carbon::parse(today(config('flux.display_timezone') ?? config('app.timezone'))->toDateString());
            $yearStart = Carbon::create($this->getData('year') ?? $today->year);

            resolve_static(Employee::class, 'query')
                ->whereHas('vacationCarryOverRule', fn (Builder $query) => $query->where('is_active', true))
                ->employed($yearStart)
                ->with('vacationCarryOverRule')
                ->each(function (Employee $employee) use ($today, $yearStart, $adjustments): void {
                    $expiresAt = $this->expiresAt($employee->vacationCarryOverRule, $yearStart);

                    // Any carryover booked between the start of the year and the expiry, also by hand,
                    // counts as the carryover of this year
                    $carryover = $this->bookedCarryover(
                        $employee,
                        $yearStart,
                        $expiresAt?->copy()->subDay() ?? $yearStart->copy()->endOfYear()
                    );

                    if (is_null($carryover)) {
                        $carryover = $this->carryoverAmount($employee, $yearStart);

                        if (bccomp($carryover, 0) !== 0) {
                            $adjustments->push(
                                $this->book($employee, $carryover, $yearStart, __('Automatic carryover'))
                            );
                        }
                    }

                    if (! $expiresAt
                        || $today->lt($expiresAt)
                        || bccomp($carryover, 0) !== 1
                        || ! is_null($this->bookedCarryover($employee, $expiresAt, $expiresAt))
                    ) {
                        return;
                    }

                    // Vacation taken until the expiry date uses up the carried over days first
                    $forfeited = bcsub(
                        $carryover,
                        $employee->getUsedVacationDays($yearStart, $expiresAt->copy()->subDay())
                    );

                    if (bccomp($forfeited, 0) === 1) {
                        $adjustments->push(
                            $this->book(
                                $employee,
                                bcmul($forfeited, -1),
                                $expiresAt,
                                __('Automatic carryover expiry')
                            )
                        );
                    }
                });
        });

        return $adjustments;
    }

    protected function book(
        Employee $employee,
        string $amount,
        Carbon $date,
        string $description
    ): EmployeeBalanceAdjustment {
        $adjustment = app(EmployeeBalanceAdjustment::class, [
            'attributes' => [
                'employee_id' => $employee->getKey(),
                'type' => EmployeeBalanceAdjustmentTypeEnum::VacationCarryover,
                'reason' => EmployeeBalanceAdjustmentReasonEnum::Carryover,
                'amount' => $amount,
                'effective_date' => $date,
                'description' => $description,
            ],
        ]);
        $adjustment->save();

        return $adjustment;
    }

    /**
     * Null when no carryover was ever booked in the period. A deleted booking counts as booked,
     * so a booking HR removed does not come back, but only live bookings add to the amount.
     */
    protected function bookedCarryover(Employee $employee, Carbon $from, Carbon $until): ?string
    {
        $query = $employee->employeeBalanceAdjustments()
            ->withTrashed()
            ->where('type', EmployeeBalanceAdjustmentTypeEnum::VacationCarryover)
            ->whereDate('effective_date', '>=', $from)
            ->whereDate('effective_date', '<=', $until);

        return $query->exists() ? (string) $query->withoutTrashed()->sum('amount') : null;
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
