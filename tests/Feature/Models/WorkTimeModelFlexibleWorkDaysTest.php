<?php

use Carbon\Carbon;
use FluxErp\Actions\AbsenceRequest\ApproveAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\CreateAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\RejectAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\RevokeAbsenceRequest;
use FluxErp\Actions\EmployeeDay\CloseEmployeeDay;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Actions\WorkTimeModel\UpdateWorkTimeModel;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\DayPartEnum;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Livewire\Settings\WorkTimeModel as WorkTimeModelSettings;
use FluxErp\Livewire\Widgets\Employee\VacationYearlyOverview;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Employee;
use FluxErp\Models\Holiday;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeModel;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-08-03 10:00:00'));

    $this->workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Shifts',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff->value,
        'has_fixed_hours' => true,
        'has_flexible_work_days' => true,
    ])
        ->validate()
        ->execute();

    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'employment_date' => '2026-01-01',
        'is_active' => true,
    ]);

    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $this->employee->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
        'valid_from' => '2026-01-01',
        'annual_vacation_days' => 30,
    ]);

    $this->absenceType = fn (array $attributes): AbsenceType => app(AbsenceType::class)->create(array_merge([
        'name' => 'Absence',
        'code' => 'ABS',
        'color' => '#0891b2',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
        'affects_vacation' => false,
        'is_active' => true,
    ], $attributes));
    $this->vacation = ($this->absenceType)(['name' => 'Vacation', 'code' => 'VAC', 'affects_vacation' => true]);

    $this->absent = fn (
        string $from,
        ?string $to = null,
        ?AbsenceType $type = null,
        string $dayPart = AbsenceRequestDayPartEnum::FullDay
    ): AbsenceRequest => app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => ($type ?? $this->vacation)->getKey(),
        'start_date' => $from,
        'end_date' => $to ?? $from,
        'day_part' => $dayPart,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    $this->work = fn (string $date, int $hours): WorkTime => app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'employee_id' => $this->employee->getKey(),
        'started_at' => $date . ' 08:00:00',
        'ended_at' => Carbon::parse($date . ' 08:00:00')->addHours($hours),
        'total_time_ms' => $hours * 3600000,
        'is_daily_work_time' => true,
        'is_locked' => true,
        'is_pause' => false,
    ]);

    $this->closeWeek = function (string $monday): float {
        foreach (range(0, 6) as $day) {
            CloseEmployeeDay::make([
                'employee_id' => $this->employee->getKey(),
                'date' => Carbon::parse($monday)->addDays($day)->toDateString(),
            ])
                ->validate()
                ->execute();
        }

        return (float) $this->employee->employeeDays()
            ->whereBetween('date', [$monday, Carbon::parse($monday)->addDays(6)->toDateString()])
            ->sum('plus_minus_overtime_hours');
    };

    $this->used = fn (): float => (float) $this->employee->fresh()->getUsedVacationDays(
        Carbon::parse('2026-01-01'),
        Carbon::parse('2026-12-31')
    );
});

test('overtime of a week is counted against the weekly hours on whichever days were worked', function (): void {
    foreach (range(10, 14) as $day) {
        ($this->work)('2026-06-' . $day, 9);
    }

    expect(($this->closeWeek)('2026-06-08'))->toEqual(5);
});

test('a week with less than the weekly hours leaves missing hours, for hourly staff too', function (?string $salaryType): void {
    $this->employee->update(['salary_type' => $salaryType]);

    foreach (range(11, 14) as $day) {
        ($this->work)('2026-06-' . $day, 9);
    }

    expect(($this->closeWeek)('2026-06-08'))->toEqual(-4);
})->with([null, 'hourly']);

test('a schedule left on the model does not matter', function (): void {
    foreach (range(1, 5) as $weekday) {
        $this->workTimeModel->schedules()->create(['week_number' => 1, 'weekday' => $weekday, 'work_hours' => 4]);
    }

    foreach (range(10, 14) as $day) {
        ($this->work)('2026-06-' . $day, 8);
    }

    expect(($this->closeWeek)('2026-06-08'))->toEqual(0);
});

test('only days with work or a counted absence are work days', function (): void {
    ($this->work)('2026-06-13', 8);
    ($this->absent)('2026-06-14');
    ($this->closeWeek)('2026-06-08');

    expect($this->employee->employeeDays()->where('is_work_day', true)->orderBy('date')->pluck('date')
        ->map(fn (Carbon $date): string => $date->toDateString())
        ->all()
    )->toBe(['2026-06-13', '2026-06-14']);
});

test('vacation on a weekend counts and is credited with a daily share of the weekly hours', function (): void {
    foreach (range(8, 10) as $day) {
        ($this->work)('2026-06-' . $day, 8);
    }

    $absenceRequest = ($this->absent)('2026-06-13', '2026-06-14');

    expect($absenceRequest->work_days_affected)->toEqual(2)
        ->and($absenceRequest->work_hours_affected)->toEqual(16)
        ->and(($this->used)())->toEqual(2)
        ->and(($this->closeWeek)('2026-06-08'))->toEqual(0);
});

test('a whole week off costs the work days per week as one request', function (): void {
    expect(($this->absent)('2026-06-15', '2026-06-28')->work_days_affected)->toEqual(10)
        ->and(($this->used)())->toEqual(10)
        ->and(($this->closeWeek)('2026-06-15'))->toEqual(0);
});

test('a whole week off costs the work days per week as one request per day, in any order', function (array $days): void {
    foreach ($days as $day) {
        ($this->absent)('2026-06-' . $day);
    }

    expect(($this->used)())->toEqual(5)
        ->and((float) AbsenceRequest::query()->sum('work_days_affected'))->toEqual(5)
        ->and(($this->closeWeek)('2026-06-15'))->toEqual(0);
})->with([
    'in order' => [[15, 16, 17, 18, 19, 20, 21]],
    'backwards' => [[21, 20, 19, 18, 17, 16, 15]],
]);

test('removing an absence frees its place in the week for the later days', function (): void {
    $monday = ($this->absent)('2026-06-15');
    $rest = ($this->absent)('2026-06-16', '2026-06-21');

    expect($rest->work_days_affected)->toEqual(4);

    $monday->delete();

    expect(($this->used)())->toEqual(5)
        ->and($rest->fresh()->work_days_affected)->toEqual(5);
});

test('moving an absence to another week updates both weeks', function (): void {
    $moved = ($this->absent)('2026-06-15');
    $rest = ($this->absent)('2026-06-16', '2026-06-21');

    $moved->state = AbsenceRequestStateEnum::Pending;
    $moved->start_date = '2026-06-22';
    $moved->end_date = '2026-06-22';
    $moved->save();

    expect($rest->fresh()->work_days_affected)->toEqual(5)
        ->and(($this->used)())->toEqual(5);
});

test('sick days take places in the week as well', function (): void {
    $sick = ($this->absenceType)(['name' => 'Sick', 'code' => 'SICK', 'affects_sick_leave' => true]);
    ($this->absent)('2026-06-15', '2026-06-18', $sick);

    expect(($this->absent)('2026-06-19', '2026-06-21')->work_days_affected)->toEqual(1)
        ->and(($this->used)())->toEqual(1)
        ->and(($this->closeWeek)('2026-06-15'))->toEqual(0);
});

test('a holiday on one of the usual work days saves a vacation day, one on the weekend does not', function (
    string $holiday,
    int $days
): void {
    app(Holiday::class)->create([
        'name' => 'Holiday',
        'date' => $holiday,
        'day_part' => DayPartEnum::FullDay,
        'is_active' => true,
    ]);

    expect(($this->absent)('2026-06-15', '2026-06-21')->work_days_affected)->toEqual($days)
        ->and(($this->closeWeek)('2026-06-15'))->toEqual(0);
})->with([
    'thursday' => ['2026-06-18', 4],
    'sunday' => ['2026-06-21', 5],
]);

test('half days on a weekend count half', function (): void {
    expect(($this->absent)('2026-06-20', dayPart: AbsenceRequestDayPartEnum::FirstHalf)->work_days_affected)
        ->toEqual(0.5)
        ->and(($this->absent)('2026-06-20', dayPart: AbsenceRequestDayPartEnum::SecondHalf)->work_days_affected)
        ->toEqual(0.5);
});

test('the balance check of a new request sees the days already taken in the week', function (): void {
    ($this->absent)('2026-06-15', '2026-06-19');

    $absenceRequest = CreateAbsenceRequest::make([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $this->vacation->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => '2026-06-20',
        'end_date' => '2026-06-21',
    ])
        ->validate()
        ->execute();

    expect($absenceRequest->work_days_affected)->toEqual(0);
});

test('without fixed hours weekend vacation counts and there is no overtime', function (): void {
    UpdateWorkTimeModel::make([
        'id' => $this->workTimeModel->getKey(),
        'has_fixed_hours' => false,
        'has_flexible_work_days' => true,
        'work_days_per_week' => 3,
    ])
        ->validate()
        ->execute();

    ($this->work)('2026-06-10', 9);

    expect(($this->absent)('2026-06-15', '2026-06-21')->work_days_affected)->toEqual(3)
        ->and(($this->absent)('2026-06-27', '2026-06-28')->work_days_affected)->toEqual(2)
        ->and(($this->closeWeek)('2026-06-08'))->toEqual(0);
});

test('without flexible work days nothing changes', function (): void {
    UpdateWorkTimeModel::make([
        'id' => $this->workTimeModel->getKey(),
        'has_flexible_work_days' => false,
    ])
        ->validate()
        ->execute();

    foreach (range(10, 14) as $day) {
        ($this->work)('2026-06-' . $day, 9);
    }

    ($this->closeWeek)('2026-06-08');

    expect(($this->absent)('2026-06-15', '2026-06-21')->work_days_affected)->toEqual(5)
        ->and(($this->absent)('2026-06-27', '2026-06-28')->work_days_affected)->toEqual(0)
        ->and($this->employee->employeeDays()->whereDate('date', '2026-06-08')->sole()->is_work_day)->toBeTrue()
        ->and($this->employee->employeeDays()->whereDate('date', '2026-06-13')->sole()->is_work_day)->toBeFalse();
});

test('flexible work days need the number of work days per week', function (): void {
    CreateWorkTimeModel::assertValidationErrors([
        'name' => 'Shifts',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff->value,
        'has_flexible_work_days' => true,
    ], 'work_days_per_week');
});

test('the vacation overview counts the same days', function (): void {
    ($this->absent)('2026-06-15', '2026-06-21');
    ($this->absent)('2026-06-27', '2026-06-28');

    $year = collect(
        Livewire::test(VacationYearlyOverview::class, ['employeeId' => $this->employee->getKey()])
            ->instance()
            ->yearlyData
    )
        ->firstWhere('year', 2026);

    expect((float) data_get($year, 'requested_days'))->toEqual(7)
        ->and((float) data_get($year, 'used_days'))->toEqual(7);
});

test('the settings page stores flexible work days', function (): void {
    $workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Office',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
    ]);

    Livewire::test(WorkTimeModelSettings::class, ['id' => $workTimeModel->getKey()])
        ->assertSet('workTimeModelForm.has_flexible_work_days', false)
        ->set('workTimeModelForm.has_flexible_work_days', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($workTimeModel->fresh()->has_flexible_work_days)->toBeTrue();
});

test('a change of the work time model during the week keeps the days before it', function (): void {
    $hourly = CreateWorkTimeModel::make([
        'name' => 'By the hour',
        'cycle_weeks' => 1,
        'weekly_hours' => 0,
        'annual_vacation_days' => 0,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff->value,
        'has_fixed_hours' => false,
    ])
        ->validate()
        ->execute();
    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $this->employee->getKey(),
        'work_time_model_id' => $hourly->getKey(),
        'valid_from' => '2026-06-18',
        'annual_vacation_days' => 0,
    ]);

    expect(($this->absent)('2026-06-15', '2026-06-17')->work_days_affected)->toEqual(3);
});

test('moving only the dates of an approved absence updates the others of the week', function (): void {
    $moved = ($this->absent)('2026-06-15');
    $rest = ($this->absent)('2026-06-16', '2026-06-21');

    $moved->fresh()->update(['start_date' => '2026-06-22', 'end_date' => '2026-06-22']);

    expect($rest->fresh()->work_days_affected)->toEqual(5);
});

test('worked days take places before absences', function (): void {
    $sick = ($this->absenceType)(['name' => 'Sick', 'code' => 'SICK', 'affects_sick_leave' => true]);
    foreach (range(15, 17) as $day) {
        ($this->work)('2026-06-' . $day, 8);
    }

    expect(($this->absent)('2026-06-18', '2026-06-21', $sick)->work_days_affected)->toEqual(2)
        ->and(($this->closeWeek)('2026-06-15'))->toEqual(0);
});

test('vacation on the weekend after a full work week costs nothing', function (): void {
    $vacation = ($this->absent)('2026-06-20', '2026-06-21');
    expect($vacation->work_days_affected)->toEqual(2);

    foreach (range(15, 19) as $day) {
        ($this->work)('2026-06-' . $day, 8);
    }

    expect(($this->closeWeek)('2026-06-15'))->toEqual(0)
        ->and($vacation->fresh()->work_days_affected)->toEqual(0)
        ->and(($this->used)())->toEqual(0);
});

test('a worked day inside a vacation is not used, half a day off shares the place of the work', function (): void {
    ($this->work)('2026-06-15', 8);
    ($this->work)('2026-06-22', 4);

    expect(($this->absent)('2026-06-15', '2026-06-21')->work_days_affected)->toEqual(4)
        ->and(($this->absent)('2026-06-22', dayPart: AbsenceRequestDayPartEnum::FirstHalf)->work_days_affected)
        ->toEqual(0.5);
});

test('sick days count before vacation days', function (): void {
    $sick = ($this->absenceType)(['name' => 'Sick', 'code' => 'SICK', 'affects_sick_leave' => true]);
    $vacation = ($this->absent)('2026-06-15', '2026-06-19');
    $sickLeave = ($this->absent)('2026-06-20', '2026-06-21', $sick);

    expect($sickLeave->work_days_affected)->toEqual(2)
        ->and($vacation->fresh()->work_days_affected)->toEqual(3)
        ->and(($this->used)())->toEqual(3);
});

test('a change closes only days of its own weeks again', function (): void {
    ($this->absent)('2026-06-01', '2026-06-21');
    $days = $this->employee->employeeDays();
    $days->clone()->update(['target_hours' => 1]);

    ($this->absent)('2026-06-22');
    app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $this->vacation->getKey(),
        'start_date' => '2026-06-15',
        'end_date' => '2026-06-15',
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => AbsenceRequestStateEnum::Pending,
    ]);
    expect($days->clone()->where('target_hours', 1)->count())->toBe(21);

    ($this->absent)('2026-06-15');
    expect($days->clone()->whereDate('date', '<', '2026-06-15')->where('target_hours', 1)->count())->toBe(14)
        ->and($days->clone()->whereBetween('date', ['2026-06-15', '2026-06-21'])->where('target_hours', 1)->count())
        ->toBe(0);
});

test('approving, revoking and rejecting through the actions updates the week', function (): void {
    $this->employee->update(['user_id' => null]);

    $rest = ($this->absent)('2026-06-16', '2026-06-21');
    $monday = app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $this->vacation->getKey(),
        'start_date' => '2026-06-15',
        'end_date' => '2026-06-15',
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => AbsenceRequestStateEnum::Pending,
    ]);
    $affected = fn (): float => (float) $rest->fresh()->work_days_affected;

    expect($affected())->toEqual(5);
    ApproveAbsenceRequest::make(['id' => $monday->getKey()])->validate()->execute();
    expect($affected())->toEqual(4);
    RevokeAbsenceRequest::make(['id' => $monday->getKey()])->validate()->execute();
    expect($affected())->toEqual(5);
    RejectAbsenceRequest::make(['id' => $monday->getKey()])->validate()->execute();
    expect($affected())->toEqual(5);
});

test('half a day in a full week leaves the other days', function (): void {
    ($this->absent)('2026-06-15', dayPart: AbsenceRequestDayPartEnum::FirstHalf);

    expect(($this->absent)('2026-06-16', '2026-06-21')->work_days_affected)->toEqual(4)
        ->and(($this->used)())->toEqual(4.5);
});

test('an update cannot take the work days from a flexible model', function (): void {
    UpdateWorkTimeModel::make(['id' => $this->workTimeModel->getKey(), 'work_days_per_week' => null])->validate();
})->throws(ValidationException::class);

test('an update can turn on flexible work days when the model has its work days', function (): void {
    $this->workTimeModel->update(['has_flexible_work_days' => false]);

    UpdateWorkTimeModel::make(['id' => $this->workTimeModel->getKey(), 'has_flexible_work_days' => true])
        ->validate()
        ->execute();

    expect($this->workTimeModel->fresh()->has_flexible_work_days)->toBeTrue();
});

test('work on a holiday does not take a second place', function (): void {
    $sick = ($this->absenceType)(['name' => 'Sick', 'code' => 'SICK', 'affects_sick_leave' => true]);
    app(Holiday::class)->create([
        'name' => 'Holiday',
        'date' => '2026-06-17',
        'day_part' => DayPartEnum::FullDay,
        'is_active' => true,
    ]);
    foreach (range(15, 17) as $day) {
        ($this->work)('2026-06-' . $day, 8);
    }

    expect(($this->absent)('2026-06-18', '2026-06-21', $sick)->work_days_affected)->toEqual(2)
        ->and(($this->closeWeek)('2026-06-15'))->toEqual(8);
});

test('a removed work time gives its place back once the day is closed again', function (): void {
    $workTime = ($this->work)('2026-06-15', 8);
    $vacation = ($this->absent)('2026-06-16', '2026-06-21');
    ($this->closeWeek)('2026-06-15');
    expect($vacation->fresh()->work_days_affected)->toEqual(4);

    $workTime->delete();
    ($this->closeWeek)('2026-06-15');

    expect($vacation->fresh()->work_days_affected)->toEqual(5);
});

test('a week over the end of a month is counted as one week', function (): void {
    $vacation = ($this->absent)('2026-06-29', '2026-06-30');
    foreach (['01', '02', '03', '04', '05'] as $day) {
        ($this->work)('2026-07-' . $day, 8);
    }

    expect(($this->closeWeek)('2026-06-29'))->toEqual(0)
        ->and($vacation->fresh()->work_days_affected)->toEqual(0);
});

test('a few seconds of work take a place as well', function (): void {
    $vacation = ($this->absent)('2026-06-15', '2026-06-19');
    ($this->closeWeek)('2026-06-15');
    expect($vacation->fresh()->work_days_affected)->toEqual(5);

    app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'employee_id' => $this->employee->getKey(),
        'started_at' => '2026-06-20 08:00:00',
        'ended_at' => '2026-06-20 08:00:10',
        'is_daily_work_time' => true,
        'is_locked' => true,
        'is_pause' => false,
    ]);

    expect($vacation->fresh()->work_days_affected)->toEqual(4);
});
