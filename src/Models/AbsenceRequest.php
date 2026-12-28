<?php

namespace FluxErp\Models;

use Carbon\Carbon;
use FluxErp\Actions\EmployeeDay\CloseEmployeeDay;
use FluxErp\Actions\EmployeeDay\DeleteEmployeeDay;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\DayPartEnum;
use FluxErp\Models\Pivots\AbsenceRequestEmployeeDay;
use FluxErp\Models\Pivots\AbsenceRequestSubstitute;
use FluxErp\Traits\Model\Commentable;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\SoftDeletes;
use FluxErp\Traits\Model\Trackable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class AbsenceRequest extends FluxModel implements HasMedia, InteractsWithDataTables
{
    use Commentable, HasUserModification, HasUuid, InteractsWithMedia, LogsActivity, SoftDeletes, Trackable;

    public ?string $stateChangeComment = null;

    protected static function booted(): void
    {
        static::saving(function (AbsenceRequest $absenceRequest): void {
            if ($absenceRequest->day_part?->value !== AbsenceRequestDayPartEnum::Time) {
                $absenceRequest->start_time = null;
                $absenceRequest->end_time = null;
            }

            if ($absenceRequest
                ->isDirty([
                    'employee_id',
                    'day_part',
                    'start_date',
                    'end_date',
                    'start_time',
                    'end_time',
                ])
                || ($absenceRequest->isDirty(['absence_type_id', 'state']) && $absenceRequest->hasFlexibleWorkDays())
            ) {
                $absenceRequest->days_requested = $absenceRequest->start_date
                    ->diffInDays($absenceRequest->end_date, absolute: true) + 1;
                $absenceRequest->work_hours_affected = $absenceRequest->calculateWorkHoursAffected();
                $absenceRequest->work_days_affected = $absenceRequest->calculateWorkDaysAffected();
            }
        });

        static::saved(function (AbsenceRequest $absenceRequest): void {
            if (! $absenceRequest->wasChanged('state') && ! $absenceRequest->wasRecentlyCreated) {
                return;
            }

            activity()
                ->performedOn($absenceRequest)
                ->causedBy(auth()->user())
                ->event($absenceRequest->state->value)
                ->useLog('absence_request_state_changes')
                ->log($absenceRequest->stateChangeComment ?? '');

            $absenceRequest->stateChangeComment = null;

            $employeeDays = $absenceRequest->recloseEmployeeDays();

            if ($absenceRequest->state === AbsenceRequestStateEnum::Approved) {
                $current = $absenceRequest->start_date->copy();
                while ($current->lte($absenceRequest->end_date)) {
                    if ($employeeDays->doesntContain($current)
                        && $absenceRequest->employee->isWorkDay($current, true)
                    ) {
                        CloseEmployeeDay::make([
                            'employee_id' => $absenceRequest->employee_id,
                            'date' => $current,
                        ])
                            ->validate()
                            ->execute();
                    }

                    $current->addDay();
                }
            }
        });

        static::saved(function (AbsenceRequest $absenceRequest): void {
            $wasApproved = $absenceRequest->getOriginal('state') === AbsenceRequestStateEnum::Approved;
            $isApproved = $absenceRequest->state === AbsenceRequestStateEnum::Approved;

            if ($wasApproved !== $isApproved
                || (
                    $isApproved
                    && $absenceRequest->wasChanged(['absence_type_id', 'day_part', 'start_date', 'end_date'])
                )
            ) {
                $absenceRequest->recalculateFlexibleWeeks();
            }
        });

        static::deleted(function (AbsenceRequest $absenceRequest): void {
            $absenceRequest->recloseEmployeeDays();

            if ($absenceRequest->state === AbsenceRequestStateEnum::Approved) {
                $absenceRequest->recalculateFlexibleWeeks();
            }
        });
    }

    public static function recalculateWeeks(int $employeeId, Carbon $start, Carbon $end, ?int $exceptId = null): void
    {
        $start = $start->copy()->startOfWeek(Carbon::MONDAY);
        $end = $end->copy()->endOfWeek(Carbon::SUNDAY);

        resolve_static(AbsenceRequest::class, 'query')
            ->whereKeyNot($exceptId)
            ->where('employee_id', $employeeId)
            ->where('state', AbsenceRequestStateEnum::Approved)
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->get()
            ->each(function (AbsenceRequest $absenceRequest) use ($start, $end): void {
                $absenceRequest->work_hours_affected = $absenceRequest->calculateWorkHoursAffected();
                $absenceRequest->work_days_affected = $absenceRequest->calculateWorkDaysAffected();
                $absenceRequest->saveQuietly();
                $absenceRequest->recloseEmployeeDays($start, $end);
            });
    }

    protected function casts(): array
    {
        return [
            'state' => AbsenceRequestStateEnum::class,
            'day_part' => AbsenceRequestDayPartEnum::class,
            'start_date' => 'date',
            'end_date' => 'date',
            'sick_note_issued_date' => 'date',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'is_emergency' => 'boolean',
        ];
    }

    // Relations
    public function absenceType(): BelongsTo
    {
        return $this->belongsTo(AbsenceType::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function employeeDays(): BelongsToMany
    {
        return $this->belongsToMany(EmployeeDay::class, 'absence_request_employee_day')
            ->using(AbsenceRequestEmployeeDay::class);
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by_id');
    }

    public function substitutes(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'absence_request_substitute')
            ->using(AbsenceRequestSubstitute::class);
    }

    // Public methods
    public function allowsMediaAccess(): bool
    {
        return $this->employee?->user_id === auth()->id()
            || user_can_access_route('human-resources.absence-requests.show');
    }

    public function calculateWorkDaysAffected(
        ?Carbon $date = null,
        bool $applyDeduction = true
    ): string|float {
        $deductionRate = $applyDeduction ? ($this->absenceType->percentage_deduction ?? 1) : 1;
        $dayPartFraction = match ($this->day_part?->value) {
            DayPartEnum::FullDay => 1,
            DayPartEnum::FirstHalf, DayPartEnum::SecondHalf, => 0.5,
            default => 0,
        };

        $totalDays = 0;

        foreach ($this->getAffectedWorkDays($date ?? $this->start_date, $date ?? $this->end_date) as $current) {
            $fraction = $this->withoutHalfDayHoliday(
                $current,
                $this->getDayPartFractionByTime($current) ?? $dayPartFraction
            );

            // Apply the deduction rate to get the actual days affected
            $totalDays = bcadd(
                $totalDays,
                bcround(bcmul($fraction, $deductionRate), 2)
            );
        }

        return $totalDays;
    }

    public function calculateWorkHoursAffected(
        ?Carbon $date = null,
        bool $applyDeduction = true
    ): string|int|float {
        $deductionRate = $applyDeduction ? ($this->absenceType->percentage_deduction ?? 1) : 1;
        $dayPartFraction = match ($this->day_part?->value) {
            DayPartEnum::FullDay => 1,
            DayPartEnum::FirstHalf, DayPartEnum::SecondHalf, => 0.5,
            default => 0,
        };

        $totalHours = 0;

        foreach ($this->getAffectedWorkDays($date ?? $this->start_date, $date ?? $this->end_date) as $current) {
            $fraction = $this->withoutHalfDayHoliday(
                $current,
                $this->getDayPartFractionByTime($current) ?? $dayPartFraction
            );

            $totalHours = bcadd(
                $totalHours,
                bcmul(
                    bcmul($this->getDailyWorkHours($current), $fraction),
                    $deductionRate
                )
            );
        }

        return $totalHours;
    }

    public function failsAbsencePolicies(): ?array
    {
        return $this->absenceType
            ->absencePolicies
            ->map(fn (AbsencePolicy $policy) => $policy->validateRequest($this))
            ->filter()
            ->toArray();
    }

    public function getAffectedWorkDays(Carbon $start, Carbon $end): Collection
    {
        $workDays = collect();
        $weeks = [];

        for ($current = $start->copy(); $current->lte($end); $current->addDay()) {
            $workTimeModel = $this->employee->getWorkTimeModel($current);

            if ($workTimeModel?->has_flexible_work_days) {
                $monday = $current->copy()->startOfWeek(Carbon::MONDAY);
                $weeks[$monday->toDateString()] ??= $this->getCountedDatesOfWeek(
                    $monday,
                    $workTimeModel->work_days_per_week ?? 0
                );
                $isAffected = in_array($current->toDateString(), $weeks[$monday->toDateString()]);
            } else {
                $isAffected = $this->employee->isWorkDay($current, true);
            }

            if ($isAffected) {
                $workDays->push($current->copy());
            }
        }

        return $workDays;
    }

    public function getAvatarUrl(): ?string
    {
        return route('avatar', [
            'text' => $this->absenceType->code,
            'color' => Str::after($this->absenceType->color, '#'),
        ]);
    }

    public function getDescription(): ?string
    {
        return Str::limit($this->reason, 50);
    }

    public function getLabel(): ?string
    {
        return $this->absenceType->name
            . ' - '
            . $this->employee->name
            . ' (' . $this->start_date->format('Y-m-d')
            . ' ' . __('to') . ' ' . $this->end_date->format('Y-m-d')
            . ')';
    }

    public function getUrl(): ?string
    {
        return route('human-resources.absence-requests.show', $this->id);
    }

    public function intersections(array $excludeStates = []): Builder
    {
        return static::query()
            ->whereKeyNot($this->getKey())
            ->where('employee_id', $this->employee_id)
            ->when($excludeStates, fn (Builder $query) => $query->whereNotIn('state', $excludeStates))
            ->where(function (Builder $query): void {
                $query
                    ->where('start_date', '<=', $this->end_date)
                    ->where('end_date', '>=', $this->start_date)
                    ->where(fn (Builder $query) => $query
                        ->where('day_part', DayPartEnum::FullDay)
                        ->orWhere('day_part', $this->day_part?->value)
                        ->when(
                            $this->day_part?->value === AbsenceRequestDayPartEnum::Time,
                            fn (Builder $query) => $query
                                ->where('start_time', '<=', $this->end_time)
                                ->where('end_time', '>=', $this->start_time)
                        )
                    );
            });
    }

    public function isInBlackoutPeriod(): bool
    {
        return resolve_static(VacationBlackout::class, 'query')
            ->where('is_active', true)
            ->where(function (Builder $query): void {
                $query->where('start_date', '<=', $this->end_date)
                    ->where('end_date', '>=', $this->start_date);
            })
            ->where(function (Builder $query): void {
                $query->whereHas(
                    'employees',
                    fn (Builder $query) => $query->whereKey($this->employee_id)
                )
                    ->orWhereHas(
                        'locations',
                        fn (Builder $query) => $query->whereKey($this->employee->location_id)
                    )
                    ->orWhereHas(
                        'employeeDepartments',
                        fn (Builder $query) => $query->whereKey($this->employee->employee_department_id)
                    );
            })
            ->exists();
    }

    public function recloseEmployeeDays(?Carbon $start = null, ?Carbon $end = null): Collection
    {
        $employeeDays = $this->employeeDays()
            ->when($start, fn (Builder $query) => $query->whereDate('date', '>=', $start))
            ->when($end, fn (Builder $query) => $query->whereDate('date', '<=', $end))
            ->pluck('date', 'id');

        if ($employeeDays->isEmpty()) {
            return $employeeDays;
        }

        $employee = resolve_static(Employee::class, 'query')
            ->withTrashed()
            ->whereKey($this->employee_id)
            ->first(['id', 'employment_date', 'termination_date', 'is_active', 'deleted_at']);

        // The days of an inactive or archived employee stay as they are
        if (! $employee || $employee->trashed() || ! $employee->is_active) {
            return $employeeDays;
        }

        $approvedAbsenceRequests = resolve_static(AbsenceRequest::class, 'query')
            ->where('employee_id', $this->employee_id)
            ->where('state', AbsenceRequestStateEnum::Approved)
            ->whereDate('start_date', '<=', $employeeDays->max())
            ->whereDate('end_date', '>=', $employeeDays->min())
            ->get(['id', 'start_date', 'end_date']);

        foreach ($employeeDays as $employeeDayId => $date) {
            // A future day without an approved absence request is closed again when it comes
            if (! $employee->isEmployed($date)
                || (
                    $date->isFuture()
                    && $approvedAbsenceRequests->doesntContain(
                        fn (AbsenceRequest $absenceRequest) => $date->between(
                            $absenceRequest->start_date,
                            $absenceRequest->end_date
                        )
                    )
                )
            ) {
                DeleteEmployeeDay::make(['id' => $employeeDayId])
                    ->validate()
                    ->execute();

                continue;
            }

            CloseEmployeeDay::make([
                'employee_id' => $this->employee_id,
                'date' => $date,
            ])
                ->validate()
                ->execute();
        }

        return $employeeDays;
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }

    // Protected methods
    protected function getCountedDatesOfWeek(Carbon $monday, int $workDaysPerWeek): array
    {
        $absences = resolve_static(AbsenceRequest::class, 'query')
            ->whereKeyNot($this->getKey())
            ->where('employee_id', $this->employee_id)
            ->where('state', AbsenceRequestStateEnum::Approved)
            ->whereDate('start_date', '<=', $monday->copy()->addDays(6))
            ->whereDate('end_date', '>=', $monday)
            ->with('absenceType:id,affects_sick_leave')
            ->get(['id', 'absence_type_id', 'day_part', 'start_date', 'end_date'])
            ->push($this);

        $workedDates = $this->employee->getWorkedDates($monday, $monday->copy()->addDays(6));
        $places = 0;
        $worked = [];
        $sick = [];
        $absent = [];

        for ($offset = 0; $offset < 7; $offset++) {
            $day = $monday->copy()->addDays($offset);
            $date = $day->toDateString();
            $isWorkDay = $this->employee->isWorkDay($day, true);

            if ($isWorkDay && $offset < $workDaysPerWeek) {
                $places++;
            }

            $absencesOfDay = $absences->filter(fn (AbsenceRequest $absenceRequest) => $day->betweenIncluded(
                $absenceRequest->start_date->copy()->startOfDay(),
                $absenceRequest->end_date->copy()->startOfDay()
            ));
            $sickLeave = $absencesOfDay->filter(
                fn (AbsenceRequest $absenceRequest) => $absenceRequest->absenceType?->affects_sick_leave
            );

            if ($isWorkDay
                && in_array($date, $workedDates)
                && $sickLeave->doesntContain(
                    fn (AbsenceRequest $absenceRequest) => $absenceRequest->day_part?->value
                        === AbsenceRequestDayPartEnum::FullDay
                )
            ) {
                $worked[] = $date;
            } elseif ($isWorkDay && $sickLeave->isNotEmpty()) {
                $sick[] = $date;
            } elseif ($isWorkDay && $absencesOfDay->isNotEmpty()) {
                $absent[] = $date;
            }
        }

        $counted = array_slice(array_merge($sick, $absent), 0, max(0, $places - count($worked)));

        return $this->day_part?->value === AbsenceRequestDayPartEnum::FullDay
            ? $counted
            : array_merge($counted, $worked);
    }

    protected function getDailyWorkHours(Carbon $date): string|int|float
    {
        $workTimeModel = $this->employee->getWorkTimeModel($date);

        return $workTimeModel?->has_flexible_work_days
            ? $workTimeModel->getDailyWorkHours()
            : $this->employee->getDailyWorkHours($date);
    }

    protected function getDayPartFractionByTime(Carbon $date): ?string
    {
        if ($this->day_part?->value === AbsenceRequestDayPartEnum::Time) {
            $assignment = $this->employee->getWorkTimeModelAssignment($date);
            $workDay = $assignment->workTimeModel->getSchedule($date, $assignment->valid_from);

            $startTime = max($this->start_time, $workDay->start_time ?? '00:00:00');
            $endTime = min($this->end_time, $workDay->end_time ?? '23:59:59');
            $workHours = $workDay->work_hours ?? $this->getDailyWorkHours($date);

            if (bccomp($workHours, 0) === 1) {
                $absenceHours = bcround(Carbon::parse($startTime)->diffInHours(Carbon::parse($endTime)), 2);

                return bcdiv($absenceHours, $workHours);
            }
        }

        return null;
    }

    protected function hasFlexibleWorkDays(): bool
    {
        return $this->employee?->getWorkTimeModel($this->start_date)?->has_flexible_work_days
            || $this->employee?->getWorkTimeModel($this->end_date)?->has_flexible_work_days;
    }

    protected function recalculateFlexibleWeeks(): void
    {
        if (! $this->hasFlexibleWorkDays()) {
            return;
        }

        resolve_static(AbsenceRequest::class, 'recalculateWeeks', [
            'employeeId' => $this->employee_id,
            'start' => min($this->start_date, $this->getOriginal('start_date') ?? $this->start_date),
            'end' => max($this->end_date, $this->getOriginal('end_date') ?? $this->end_date),
            'exceptId' => $this->getKey(),
        ]);
    }

    protected function withoutHalfDayHoliday(Carbon $date, string|int|float $fraction): string|int|float
    {
        $holiday = resolve_static(Holiday::class, 'query')
            ->isHoliday($date, $this->employee->location_id)
            ->where('is_half_day', true)
            ->first(['id', 'day_part']);

        if (! $holiday) {
            return $fraction;
        }

        // The half covered by the holiday is no work time, so it can't be taken off
        if ($this->day_part?->value === $holiday->day_part?->value) {
            return 0;
        }

        return bccomp($fraction, '0.5', 2) === 1 ? '0.5' : $fraction;
    }
}
