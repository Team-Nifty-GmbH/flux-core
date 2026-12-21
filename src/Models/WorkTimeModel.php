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
            'has_fixed_hours' => 'boolean',
            'has_flexible_work_days' => 'boolean',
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

        if ($date && ! $this->has_flexible_work_days && $this->schedules()->exists()) {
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
        if ($this->has_flexible_work_days) {
            return null;
        }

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
