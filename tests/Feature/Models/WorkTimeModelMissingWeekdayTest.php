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

    $this->workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Part time',
        'cycle_weeks' => 1,
        'has_fixed_hours' => true,
        'weekly_hours' => 24,
        'work_days_per_week' => 3,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'is_active' => true,
    ])
        ->validate()
        ->execute();

    $this->employee = CreateEmployee::make([
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2025-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
    ])
        ->validate()
        ->execute();

    $this->workDays = fn (): array => collect(range(0, 6))
        ->map(fn (int $offset) => Carbon::parse('2025-01-13')->addDays($offset))
        ->filter(fn (Carbon $date) => $this->employee->isWorkDay($date))
        ->map(fn (Carbon $date) => $date->toDateString())
        ->values()
        ->all();
});

test('a weekday without a schedule is a day off when the model has schedules', function (): void {
    UpdateWorkTimeModel::make([
        'id' => $this->workTimeModel->getKey(),
        'schedules' => [
            [
                'week_number' => 1,
                'days' => array_map(
                    fn (int $weekday) => [
                        'weekday' => $weekday,
                        'work_hours' => in_array($weekday, [3, 4, 5]) ? 8 : 0,
                        'break_minutes' => 0,
                    ],
                    range(0, 6)
                ),
            ],
        ],
    ])
        ->validate()
        ->execute();

    expect(($this->workDays)())->toBe(['2025-01-15', '2025-01-16', '2025-01-17']);

    $vacation = CreateAbsenceType::make([
        'name' => 'Vacation',
        'code' => 'VAC',
        'color' => '#00FF00',
        'percentage_deduction' => 1.0,
        'employee_can_create' => 'yes',
        'affects_vacation' => true,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
    ])
        ->validate()
        ->execute();

    $absenceRequest = CreateAbsenceRequest::make([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $vacation->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => '2025-01-13',
        'end_date' => '2025-01-19',
    ])
        ->validate()
        ->execute();

    ApproveAbsenceRequest::make(['id' => $absenceRequest->getKey()])
        ->validate()
        ->execute();

    $usedVacationDays = $this->employee->refresh()
        ->getUsedVacationDays(Carbon::parse('2025-01-01'), Carbon::parse('2025-12-31'));

    expect(bccomp($usedVacationDays, 3))->toBe(0);
});

test('a model without schedules falls back to the work days per week', function (): void {
    expect(($this->workDays)())->toBe(['2025-01-13', '2025-01-14', '2025-01-15']);
});
