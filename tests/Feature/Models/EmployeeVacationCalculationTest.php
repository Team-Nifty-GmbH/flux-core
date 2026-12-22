<?php

use Carbon\Carbon;
use FluxErp\Actions\AbsenceRequest\ApproveAbsenceRequest;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\DayPartEnum;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Employee;
use FluxErp\Models\Holiday;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTimeModel;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->year = now()->year - 1;

    $this->workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);

    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'employment_date' => Carbon::create($this->year),
        'is_active' => true,
    ]);
});

function assignWorkTimeModel(Employee $employee, WorkTimeModel $workTimeModel, Carbon $from, ?Carbon $until = null): void
{
    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $employee->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
        'valid_from' => $from,
        'valid_until' => $until,
        'annual_vacation_days' => 30,
    ]);
}

test('vacation entitlement over several assignments is rounded once', function (): void {
    assignWorkTimeModel($this->employee, $this->workTimeModel, Carbon::create($this->year), Carbon::create($this->year, 3, 31));
    assignWorkTimeModel($this->employee, $this->workTimeModel, Carbon::create($this->year, 4));

    $end = Carbon::create($this->year, 12, 31);

    expect($this->employee->getTotalVacationDays(Carbon::create($this->year), $end, false))->toEqual(30)
        ->and($end->toDateString())->toBe($this->year . '-12-31');
});

test('vacation entitlement keeps half days and rounds fractions up to the next half day', function (string $annualVacationDays, float $expected): void {
    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $this->employee->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
        'valid_from' => Carbon::create($this->year),
        'annual_vacation_days' => $annualVacationDays,
    ]);

    expect(
        $this->employee->getTotalVacationDays(Carbon::create($this->year), Carbon::create($this->year, 12, 31), false)
    )->toEqual($expected);
})->with([
    'half day' => ['12.5', 12.5],
    'below a half day' => ['12.2', 12.5],
    'above a half day' => ['12.7', 13],
    'whole days' => ['30', 30],
]);

test('a pro rata fraction of a day is rounded up to a half day', function (): void {
    // 1 July until the end of the year is 184 of 365 days: 15.12 days of 30
    assignWorkTimeModel($this->employee, $this->workTimeModel, Carbon::create($this->year, 7));

    expect(
        $this->employee->getTotalVacationDays(Carbon::create($this->year), Carbon::create($this->year, 12, 31), false)
    )->toEqual(15.5);
});

test('an inactive holiday is a work day', function (): void {
    assignWorkTimeModel($this->employee, $this->workTimeModel, Carbon::create($this->year));
    $day = Carbon::now()->next(Carbon::MONDAY);

    app(Holiday::class)->create([
        'name' => 'Inactive Holiday',
        'date' => $day->toDateString(),
        'day_part' => DayPartEnum::FullDay,
        'is_active' => false,
    ]);

    expect($this->employee->fresh()->isWorkDay($day))->toBeTrue();
});

test('approving a vacation request checks the vacation balance', function (): void {
    assignWorkTimeModel($this->employee, $this->workTimeModel, Carbon::create($this->year));

    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Vacation',
        'code' => 'VAC',
        'color' => '#0891b2',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
        'affects_vacation' => true,
        'is_active' => true,
    ]);

    // Four weeks (20 work days) each, together more than the 30 days of the year
    $requests = collect([Carbon::create(now()->year, 3, 2), Carbon::create(now()->year, 6, 1)])
        ->map(fn (Carbon $start) => app(AbsenceRequest::class)->create([
            'employee_id' => $this->employee->getKey(),
            'absence_type_id' => $absenceType->getKey(),
            'start_date' => $start->copy()->startOfWeek(),
            'end_date' => $start->copy()->startOfWeek()->addWeeks(4)->subDays(3),
            'day_part' => AbsenceRequestDayPartEnum::FullDay,
            'state' => AbsenceRequestStateEnum::Pending,
        ]));

    ApproveAbsenceRequest::make(['id' => $requests->first()->getKey()])->validate()->execute();

    expect(fn () => ApproveAbsenceRequest::make(['id' => $requests->last()->getKey()])->validate())
        ->toThrow(ValidationException::class);
});
