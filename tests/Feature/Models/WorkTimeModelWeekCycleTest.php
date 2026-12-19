<?php

use FluxErp\Actions\AbsenceRequest\ApproveAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\CreateAbsenceRequest;
use FluxErp\Actions\AbsenceType\CreateAbsenceType;
use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Actions\WorkTimeModel\UpdateWorkTimeModel;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();

    $workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Two week cycle',
        'cycle_weeks' => 2,
        'has_fixed_hours' => true,
        'weekly_hours' => 24,
        'work_days_per_week' => 3,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'is_active' => true,
    ])->validate()->execute();

    $day = fn (int $weekday, float $hours): array => [
        'weekday' => $weekday,
        'start_time' => $hours ? '08:00' : null,
        'end_time' => $hours ? '16:00' : null,
        'work_hours' => $hours,
        'break_minutes' => 0,
    ];

    UpdateWorkTimeModel::make([
        'id' => $workTimeModel->getKey(),
        'schedules' => [
            [
                'week_number' => 1,
                'days' => array_map(
                    fn (int $weekday) => $day($weekday, in_array($weekday, [1, 2, 3]) ? 8 : 0),
                    range(0, 6)
                ),
            ],
            [
                'week_number' => 2,
                'days' => array_map(
                    fn (int $weekday) => $day($weekday, in_array($weekday, [4, 5, 6]) ? 8 : 0),
                    range(0, 6)
                ),
            ],
        ],
    ])->validate()->execute();

    $this->employee = CreateEmployee::make([
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2025-01-08',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
    ])->validate()->execute();
});

test('work days follow the week of the cycle counted from the assignment', function (): void {
    $workDays = collect(range(0, 20))
        ->map(fn (int $offset) => Carbon::parse('2025-01-06')->addDays($offset))
        ->filter(fn (Carbon $date) => $this->employee->isWorkDay($date))
        ->map(fn (Carbon $date) => $date->toDateString())
        ->values()
        ->all();

    expect($workDays)->toBe([
        '2025-01-08',
        '2025-01-16',
        '2025-01-17',
        '2025-01-18',
        '2025-01-20',
        '2025-01-21',
        '2025-01-22',
    ]);
});

test('work hours in a period follow the week of the cycle', function (): void {
    $weekTwo = $this->employee->getWorkHoursInPeriod(Carbon::parse('2025-01-13'), Carbon::parse('2025-01-19'));
    $weekOne = $this->employee->getWorkHoursInPeriod(Carbon::parse('2025-01-20'), Carbon::parse('2025-01-26'));

    expect(bccomp($weekTwo, 24))->toBe(0)
        ->and(bccomp($weekOne, 24))->toBe(0);
});

test('vacation over two weeks of the cycle uses the scheduled days of each week', function (): void {
    $vacation = CreateAbsenceType::make([
        'name' => 'Vacation',
        'code' => 'VAC',
        'color' => '#00FF00',
        'percentage_deduction' => 1.0,
        'employee_can_create' => 'yes',
        'affects_vacation' => true,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
    ])->validate()->execute();

    $absenceRequest = CreateAbsenceRequest::make([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $vacation->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => '2025-01-13',
        'end_date' => '2025-01-26',
    ])->validate()->execute();

    ApproveAbsenceRequest::make(['id' => $absenceRequest->getKey()])->validate()->execute();

    $vacationDays = $this->employee->refresh()
        ->getVacationList(Carbon::parse('2025-01-01'), Carbon::parse('2025-12-31'), false)
        ->keys()
        ->map(fn ($date) => Carbon::parse($date)->toDateString())
        ->sort()
        ->values()
        ->all();

    expect($vacationDays)->toBe([
        '2025-01-16',
        '2025-01-17',
        '2025-01-18',
        '2025-01-20',
        '2025-01-21',
        '2025-01-22',
    ])
        ->and(bccomp($this->employee->getUsedVacationDays(Carbon::parse('2025-01-01'), Carbon::parse('2025-12-31')), 6))
        ->toBe(0);
});

test('a date before the cycle start throws', function (): void {
    $this->employee
        ->getWorkTimeModel(Carbon::parse('2025-01-08'))
        ->getDailyWorkHours(Carbon::parse('2025-01-07'), Carbon::parse('2025-01-08'));
})->throws(InvalidArgumentException::class);

test('the first day of the cycle is in the first week', function (): void {
    $workTimeModel = $this->employee->getWorkTimeModel(Carbon::parse('2025-01-08'));

    expect(bccomp($workTimeModel->getDailyWorkHours(Carbon::parse('2025-01-08'), Carbon::parse('2025-01-08 14:00')), 8))
        ->toBe(0);
});
