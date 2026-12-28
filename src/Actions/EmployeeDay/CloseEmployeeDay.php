<?php

namespace FluxErp\Actions\EmployeeDay;

use Carbon\Carbon;
use FluxErp\Actions\FluxAction;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\DayPartEnum;
use FluxErp\Enums\SalaryTypeEnum;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\Holiday;
use FluxErp\Models\WorkTime;
use FluxErp\Rulesets\EmployeeDay\CloseEmployeeDayRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class CloseEmployeeDay extends FluxAction
{
    public static function calculateDayData(Employee $employee, Carbon $date): Collection
    {
        // A work time belongs to the day it started on in the display timezone,
        // a pause to the day of its daily work time.
        $dayStart = Carbon::parse($date->toDateString(), config('flux.display_timezone') ?? config('app.timezone'));
        $startedOnDay = fn (Builder $query) => $query
            ->where('started_at', '>=', $dayStart->copy()->setTimezone(config('app.timezone')))
            ->where('started_at', '<', $dayStart->copy()->addDay()->setTimezone(config('app.timezone')));

        /** @var Builder $workTimeQuery */
        $workTimeQuery = resolve_static(WorkTime::class, 'query')
            ->where(function (Builder $query) use ($employee): void {
                $query->where('employee_id', $employee->getKey());
            })
            ->where('is_daily_work_time', true)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $startedOnDay($query->whereNull('parent_id')))
                ->orWhereHas('parent', $startedOnDay)
            );

        $absenceRequestQuery = resolve_static(AbsenceRequest::class, 'query')
            ->where('employee_id', $employee->getKey())
            ->whereValueBetween($date->toDateString(), ['start_date', 'end_date'])
            ->where('state', AbsenceRequestStateEnum::Approved)
            ->with('absenceType:id,affects_overtime,affects_sick_leave,affects_vacation,percentage_deduction');

        $wasPresent = false;
        $actualHours = 0;
        $pauseTimes = 0;
        $breakTimes = 0;
        $automaticBreakMs = 0;
        $workTimeModel = $employee->getWorkTimeModel($date);

        $sickLeave = $absenceRequestQuery->clone()
            ->whereRelation('absenceType', 'affects_sick_leave', true)
            ->get(['id', 'day_part'])
            ->reduce(
                function (?string $carry, AbsenceRequest $item): ?string {
                    if (
                        in_array(DayPartEnum::FullDay, [$carry, $item->day_part?->value])
                        || ! array_diff(
                            [
                                DayPartEnum::FirstHalf,
                                DayPartEnum::SecondHalf,
                            ],
                            [$carry, $item->day_part?->value]
                        )
                    ) {
                        return DayPartEnum::FullDay;
                    }

                    return $item->day_part?->value;
                }
            );

        if ($sickLeave !== DayPartEnum::FullDay) {
            $dayWorkTimeQuery = $workTimeQuery->clone()
                ->where('is_pause', false);
            $workTimes = $dayWorkTimeQuery->sum('total_time_ms');
            $pauseTimes = $workTimeQuery->clone()
                ->where('is_pause', true)
                ->sum('total_time_ms');
            // Pause entries carry a negative time, paused time of a work time is positive
            $breakTimes = bcsub($dayWorkTimeQuery->sum('paused_time_ms'), $pauseTimes);
            $workedMs = (int) bcadd($workTimes, $pauseTimes, 0);
            $automaticBreakMs = $workTimeModel?->calculateAutomaticBreakMs(
                $workedMs,
                (int) $breakTimes
            ) ?? 0;
            $actualHours = bcdiv($workedMs - $automaticBreakMs, 3600000);
            $wasPresent = bccomp($workTimes, 0) === 1;
        }

        // Query holiday early so we can adjust target hours for half-day holidays
        $holiday = resolve_static(Holiday::class, 'query')
            ->isHoliday($date, $employee->location_id)
            ->select(['id', 'is_half_day', 'day_part'])
            ->first();

        $targetHours = 0;
        if ($isWorkDay = $employee->isWorkDay($date)) {
            $targetHours = $employee->getDailyWorkHours($date);

            // Reduce target hours for half-day holidays
            if ($holiday?->is_half_day) {
                $targetHours = bcdiv($targetHours, 2);
            }
        }

        $data = [
            'sick_hours_used' => 0,
            'sick_days_used' => 0,
            'vacation_hours_used' => 0,
            'vacation_days_used' => 0,
            'plus_minus_absence_hours' => 0,
        ];

        $usedAbsenceRequests = collect();

        if ($sickLeave === AbsenceRequestDayPartEnum::FullDay) {
            $absenceRequestQuery->whereRelation('absenceType', 'affects_vacation', false);
        }

        foreach ($absenceRequestQuery->get() as $absenceRequest) {
            if (data_get($absenceRequest, 'absenceType.affects_sick_leave')) {
                $days = $absenceRequest->calculateWorkDaysAffected($date);
                if (bccomp($days, 0) === 1) {
                    $data['sick_days_used'] = bcadd($data['sick_days_used'], $days);
                }

                $hours = $absenceRequest->calculateWorkHoursAffected($date);
                $usedAbsenceRequests->push($absenceRequest);

                if (bccomp($hours, 0) === 1) {
                    $data['sick_hours_used'] = bcadd($data['sick_hours_used'], $hours);
                }
            } elseif (data_get($absenceRequest, 'absenceType.affects_vacation')) {
                if ($wasPresent
                    && $absenceRequest->day_part?->value === AbsenceRequestDayPartEnum::FullDay
                    || $sickLeave === $absenceRequest->day_part?->value
                ) {
                    continue;
                }

                $days = $absenceRequest->calculateWorkDaysAffected($date);
                if (bccomp($days, 0) === 1) {
                    $data['vacation_days_used'] = bcadd($data['vacation_days_used'], $days);
                }

                $hours = $absenceRequest->calculateWorkHoursAffected($date);
                $usedAbsenceRequests->push($absenceRequest);

                if (bccomp($hours, 0) === 1) {
                    $data['vacation_hours_used'] = bcadd($data['vacation_hours_used'], $hours);
                }
            } elseif (data_get($absenceRequest, 'absenceType.affects_overtime')) {
                // Overtime absences (e.g. Überstundenabbau) are not added to the total
                // like sick/vacation hours. The deficit from not working (actual - target)
                // already represents the overtime deduction.
                $usedAbsenceRequests->push($absenceRequest);
            } else {
                $hours = $absenceRequest->calculateWorkHoursAffected($date);
                $usedAbsenceRequests->push($absenceRequest);

                if (bccomp($hours, 0) === 1) {
                    $data['plus_minus_absence_hours'] = bcadd($data['plus_minus_absence_hours'], $hours);
                }
            }
        }

        // ((sick hours + vacation hours + absence hours) - target hours) + actual hours = overtime
        $plusMinusOvertimeHours = bcadd(
            bcsub(
                bcadd(
                    $data['sick_hours_used'],
                    bcadd(
                        $data['vacation_hours_used'],
                        $data['plus_minus_absence_hours']
                    )
                ),
                $targetHours
            ),
            $actualHours
        );

        if ($employee->salary_type === SalaryTypeEnum::Hourly
            && ! $workTimeModel?->has_flexible_work_days
            && bccomp($plusMinusOvertimeHours, 0) === -1
        ) {
            $plusMinusOvertimeHours = 0;
        }

        if ($workTimeModel && ! $workTimeModel->has_fixed_hours) {
            $plusMinusOvertimeHours = 0;
        }

        if ($workTimeModel?->has_flexible_work_days) {
            $isWorkDay = $wasPresent || $usedAbsenceRequests->contains(
                fn (AbsenceRequest $absenceRequest) => $absenceRequest->getAffectedWorkDays($date, $date)->isNotEmpty()
            );
        }

        $data = array_map(
            fn ($value) => bccomp($value, 0) === 1 ? bcround($value, 2) : 0,
            $data
        );

        return collect(array_merge(
            [
                'holiday_id' => $holiday?->id,
                'target_hours' => bcround($targetHours, 2),
                'actual_hours' => bcround($actualHours, 2),
                'break_minutes' => bcround(bcdiv($breakTimes, 60000)),
                'automatic_break_minutes' => bcround(bcdiv($automaticBreakMs, 60000), 2),
            ],
            $data,
            [
                'plus_minus_overtime_hours' => bcround($plusMinusOvertimeHours, 2),
                'is_holiday' => (bool) $holiday,
                'is_half_day_holiday' => (bool) $holiday?->is_half_day,
                'holiday_day_part' => $holiday?->day_part?->value ?? $holiday?->day_part,
                'is_work_day' => $isWorkDay,

                'absence_requests' => $usedAbsenceRequests,
                'work_times' => $workTimeQuery->clone()
                    ->pluck('id'),
            ]
        ));
    }

    public static function models(): array
    {
        return [EmployeeDay::class];
    }

    protected function getRulesets(): string|array
    {
        return CloseEmployeeDayRuleset::class;
    }

    public function performAction(): EmployeeDay
    {
        /** @var Employee $employee */
        $employee = resolve_static(Employee::class, 'query')
            ->whereKey($this->getData('employee_id'))
            ->with(['workTimeModelHistory.workTimeModel.schedules'])
            ->first();

        $date = Carbon::parse($this->getData('date'))->startOfDay();

        $employeeDay = resolve_static(EmployeeDay::class, 'query')
            ->where('employee_id', $employee->getKey())
            ->whereDate('date', $date)
            ->first();

        $wasPresent = bccomp($employeeDay?->actual_hours ?? 0, 0) === 1;
        $dayData = static::calculateDayData($employee, $date);
        $workTimes = $dayData->pull('work_times');
        $absenceRequests = $dayData->pull('absence_requests');

        if ($employeeDay) {
            $employeeDay->fill($dayData->toArray());
        } else {
            $employeeDay = app(
                EmployeeDay::class,
                [
                    'attributes' => array_merge(
                        $dayData->toArray(),
                        [
                            'employee_id' => $employee->getKey(),
                            'date' => $date,
                        ],
                    ),
                ]
            );
        }

        $employeeDay->save();

        $workTimeChanges = $employeeDay->workTimes()->sync($workTimes);
        $employeeDay->absenceRequests()->sync($absenceRequests);

        if (($wasPresent !== (bccomp($employeeDay->actual_hours, 0) === 1) || array_filter($workTimeChanges))
            && $employee->getWorkTimeModel($date)?->has_flexible_work_days
        ) {
            resolve_static(AbsenceRequest::class, 'recalculateWeeks', [
                'employeeId' => $employee->getKey(),
                'start' => $date,
                'end' => $date,
            ]);
        }

        return $employeeDay->withoutRelations()->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (resolve_static(Employee::class, 'query')
            ->whereKey($this->getData('employee_id'))
            ->employed(Carbon::parse($this->getData('date')))
            ->doesntExist()
        ) {
            throw ValidationException::withMessages([
                'date' => ['Employee is not employed during the given date.'],
            ])
                ->errorBag('closeEmployeeDay');
        }
    }
}
