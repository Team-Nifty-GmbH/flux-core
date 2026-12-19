<?php

namespace FluxErp\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class WorkTimeModel extends FluxModel
{
    use HasUserModification, HasUuid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'overtime_compensation' => OvertimeCompensationEnum::class,
            'break_rules' => 'array',
            'has_fixed_hours' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    // Relations
    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'employee_work_time_model')
            ->using(EmployeeWorkTimeModel::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(WorkTimeModelSchedule::class);
    }

    // Public methods
    /**
     * Returns the break in milliseconds that has to be deducted on top of the stamped
     * breaks so the break rules are met. A rule applies once the work time exceeds its
     * after_hours, the deduction is the smallest one that leaves no rule unmet, so it
     * never pushes the work time below the threshold of a rule it does not need.
     */
    public function calculateAutomaticBreakMs(int $workMs, int $stampedBreakMs): int
    {
        if (! $this->break_rules || $workMs <= 0) {
            return 0;
        }

        $tiers = collect($this->break_rules)
            ->map(fn (array $rule): array => [
                'after_ms' => (int) round((float) data_get($rule, 'after_hours') * 3600000),
                'required_ms' => (int) ceil(
                    data_get($rule, 'is_percentage')
                        ? $workMs * (float) data_get($rule, 'value') / 100
                        : (float) data_get($rule, 'value') * 60000
                ),
            ])
            ->sortBy('after_ms')
            ->values()
            ->prepend(['after_ms' => null, 'required_ms' => 0]);

        $deductions = [];
        foreach ($tiers as $index => $tier) {
            $upperMs = data_get($tiers, ($index + 1) . '.after_ms');
            $deduction = max(
                0,
                $tier['required_ms'] - $stampedBreakMs,
                is_null($upperMs) ? 0 : $workMs - $upperMs
            );

            // The work time left after the deduction has to stay in this tier.
            if (is_null($tier['after_ms']) || $deduction < $workMs - $tier['after_ms']) {
                $deductions[] = $deduction;
            }
        }

        return min($deductions);
    }

    public function getDailyWorkHours(?Carbon $date = null, ?CarbonInterface $cycleStartsAt = null): string
    {
        if (! $this->has_fixed_hours) {
            return 0;
        }

        $weekday = $date?->dayOfWeekIso;

        $scheduledHours = $date
            ? $this->getSchedule($date, $cycleStartsAt)?->work_hours
            : null;

        // If schedule exists, return it (even if 0)
        if ($scheduledHours !== null) {
            return $scheduledHours;
        }

        if ($date && $this->cycle_weeks > 1 && $this->schedules()->exists()) {
            return 0;
        }

        // No schedule - only calculate fallback for days within work_days_per_week
        if ($this->weekly_hours && $this->work_days_per_week) {
            // Only return calculated hours if weekday is within work days (1-5 for 5-day week)
            if ($weekday === null || $weekday <= $this->work_days_per_week) {
                return bcdiv($this->weekly_hours, $this->work_days_per_week);
            }
        }

        return 0;
    }

    public function getSchedule(CarbonInterface $date, ?CarbonInterface $cycleStartsAt = null): ?WorkTimeModelSchedule
    {
        return $this->schedules()
            ->when(
                $this->cycle_weeks > 1,
                fn (Builder $query) => $query->where('week_number', $this->getCycleWeek($date, $cycleStartsAt))
            )
            ->where('weekday', $date->dayOfWeek)
            ->first();
    }

    // Protected methods
    protected function getCycleWeek(CarbonInterface $date, ?CarbonInterface $cycleStartsAt = null): int
    {
        $cycleWeeks = max(1, (int) $this->cycle_weeks);

        if ($cycleWeeks === 1 || ! $cycleStartsAt) {
            return 1;
        }

        if ($date->toImmutable()->startOfDay()->lt($cycleStartsAt->toImmutable()->startOfDay())) {
            throw new InvalidArgumentException('The date must not be before the start of the cycle.');
        }

        $weeks = intdiv(
            (int) round(
                $cycleStartsAt->toImmutable()->startOfWeek(CarbonInterface::MONDAY)
                    ->diffInDays($date->toImmutable()->startOfWeek(CarbonInterface::MONDAY))
            ),
            7
        );

        return $weeks % $cycleWeeks + 1;
    }
}
