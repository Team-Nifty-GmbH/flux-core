<?php

use Carbon\Carbon;
use FluxErp\Actions\AbsenceRequest\ApproveAbsenceRequest;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Employee;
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

test('full months count as twelfths of the annual vacation entitlement', function (
    int $annualVacationDays,
    int $startMonth,
    float $expected
): void {
    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $this->employee->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
        'valid_from' => Carbon::create($this->year, $startMonth),
        'annual_vacation_days' => $annualVacationDays,
    ]);

    expect(
        $this->employee->getTotalVacationDays(Carbon::create($this->year), Carbon::create($this->year, 12, 31), false)
    )->toEqual($expected);
})->with([
    'two months of 30 days' => [30, 11, 5],
    'four months of 24 days' => [24, 9, 8],
    'six months of 30 days' => [30, 7, 15],
    'four months of 20 days are rounded up' => [20, 9, 7],
    'full year of 30 days' => [30, 1, 30],
    'full year of 25 days' => [25, 1, 25],
]);

test('a started month counts by its days', function (int $startDay, float $expected): void {
    assignWorkTimeModel($this->employee, $this->workTimeModel, Carbon::create($this->year, 10, $startDay));

    expect(
        $this->employee->getTotalVacationDays(Carbon::create($this->year), Carbon::create($this->year, 12, 31), false)
    )->toEqual($expected);
})->with([
    'last day of the month' => [31, 5.5],
    '6 of 31 days are 0.48 days' => [26, 5.5],
    '7 of 31 days are 0.56 days' => [25, 6],
    'first day of the month' => [1, 7.5],
]);

test('vacation entitlement adds up over a change of the work time model', function (
    int $month,
    int $day,
    float $firstDays,
    float $secondDays,
    float $expected
): void {
    $change = Carbon::create($this->year, $month, $day);

    foreach ([
        [Carbon::create($this->year), $change->copy()->subDay(), $firstDays],
        [$change, null, $secondDays],
    ] as [$from, $until, $annualVacationDays]) {
        app(EmployeeWorkTimeModel::class)->create([
            'employee_id' => $this->employee->getKey(),
            'work_time_model_id' => $this->workTimeModel->getKey(),
            'valid_from' => $from,
            'valid_until' => $until,
            'annual_vacation_days' => $annualVacationDays,
        ]);
    }

    expect(
        $this->employee->getTotalVacationDays(Carbon::create($this->year), Carbon::create($this->year, 12, 31), false)
    )->toEqual($expected);
})->with([
    'different entitlement at the start of a month' => [7, 1, 24, 30, 27],
    'same entitlement in the middle of a month' => [3, 16, 30, 30, 30],
    'same entitlement in the middle of february' => [2, 10, 30, 30, 30],
]);

test('vacation entitlement ends with the termination date', function (int $month, int $day, float $expected): void {
    $this->employee->update(['termination_date' => Carbon::create($this->year, $month, $day)]);
    assignWorkTimeModel($this->employee, $this->workTimeModel, Carbon::create($this->year));

    expect(
        $this->employee->getTotalVacationDays(Carbon::create($this->year), Carbon::create($this->year, 12, 31), false)
    )->toEqual($expected);
})->with([
    'end of february' => [2, 28, 5],
    'end of august' => [8, 31, 20],
    'middle of march' => [3, 15, 6.5],
]);

test('full months count as twelfths in a leap year', function (string $from, string $until, float $expected): void {
    $this->employee->update(['employment_date' => '2024-01-01']);
    assignWorkTimeModel($this->employee, $this->workTimeModel, Carbon::parse($from), Carbon::parse($until));

    expect(
        $this->employee->getTotalVacationDays(Carbon::create(2024), Carbon::create(2024, 12, 31), false)
    )->toEqual($expected);
})->with([
    'full year' => ['2024-01-01', '2024-12-31', 30],
    'january and february' => ['2024-01-01', '2024-02-29', 5],
    'from march' => ['2024-03-01', '2024-12-31', 25],
]);

test('full months count as twelfths across the turn of the year', function (): void {
    assignWorkTimeModel($this->employee, $this->workTimeModel, Carbon::create($this->year, 11));

    expect(
        $this->employee->getTotalVacationDays(
            Carbon::create($this->year, 11),
            Carbon::create($this->year + 1, 1, 31),
            false
        )
    )->toEqual(7.5);
});

test('approving a vacation request checks the vacation balance', function (): void {
    $this->employee->update(['user_id' => null]);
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
