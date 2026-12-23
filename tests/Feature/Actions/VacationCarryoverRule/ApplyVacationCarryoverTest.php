<?php

use Carbon\Carbon;
use FluxErp\Actions\VacationCarryoverRule\ApplyVacationCarryover;
use FluxErp\Enums\EmployeeBalanceAdjustmentReasonEnum;
use FluxErp\Enums\EmployeeBalanceAdjustmentTypeEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeBalanceAdjustment;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\VacationCarryoverRule;
use FluxErp\Models\WorkTimeModel;

beforeEach(function (): void {
    $this->year = now()->year + 1;

    $this->rule = VacationCarryoverRule::create([
        'name' => 'Five days until March',
        'max_days' => 5,
        'expires_at_month' => 3,
        'expires_at_day' => 31,
        'is_active' => true,
    ]);

    $workTimeModel = app(WorkTimeModel::class)->create([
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
        'employment_date' => Carbon::create($this->year - 1),
        'vacation_carryover_rule_id' => $this->rule->getKey(),
        'is_active' => true,
    ]);

    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $this->employee->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
        'valid_from' => Carbon::create($this->year - 1),
        'annual_vacation_days' => 30,
    ]);
});

function bookVacationDays(Employee $employee, float $days, Carbon $date): void
{
    app(EmployeeBalanceAdjustment::class)->create([
        'employee_id' => $employee->getKey(),
        'type' => EmployeeBalanceAdjustmentTypeEnum::Vacation,
        'reason' => EmployeeBalanceAdjustmentReasonEnum::Correction,
        'amount' => -$days,
        'effective_date' => $date,
    ]);
}

function carryoverAdjustments(Employee $employee): Illuminate\Support\Collection
{
    return resolve_static(EmployeeBalanceAdjustment::class, 'query')
        ->where('employee_id', $employee->getKey())
        ->where('type', EmployeeBalanceAdjustmentTypeEnum::VacationCarryover)
        ->orderBy('effective_date')
        ->get();
}

test('remaining vacation is carried over up to the maximum of the rule', function (): void {
    bookVacationDays($this->employee, 22, Carbon::create($this->year - 1, 6));
    $this->travelTo(Carbon::create($this->year, 1, 2));

    ApplyVacationCarryover::make([])->validate()->execute();
    ApplyVacationCarryover::make([])->validate()->execute();

    $adjustments = carryoverAdjustments($this->employee);

    expect($adjustments)->toHaveCount(1)
        ->and($adjustments->first()->amount)->toEqual(5)
        ->and($adjustments->first()->effective_date->toDateString())->toBe($this->year . '-01-01')
        ->and($this->employee->fresh()->getVacationDaysBalance(now()))->toEqual(35);
});

test('an overdrawn balance is carried over in full', function (): void {
    bookVacationDays($this->employee, 33, Carbon::create($this->year - 1, 6));
    $this->travelTo(Carbon::create($this->year, 1, 2));

    ApplyVacationCarryover::make([])->validate()->execute();

    expect(carryoverAdjustments($this->employee)->first()->amount)->toEqual(-3)
        ->and($this->employee->fresh()->getVacationDaysBalance(now()))->toEqual(27);
});

test('carried over days not taken by the expiry date are removed', function (): void {
    bookVacationDays($this->employee, 22, Carbon::create($this->year - 1, 6));
    $this->travelTo(Carbon::create($this->year, 1, 2));
    ApplyVacationCarryover::make([])->validate()->execute();

    foreach ([2, 3] as $day) {
        app(EmployeeDay::class)->create([
            'employee_id' => $this->employee->getKey(),
            'date' => Carbon::create($this->year, 2, $day),
            'vacation_days_used' => 1,
        ]);
    }

    $this->travelTo(Carbon::create($this->year, 3, 31));
    ApplyVacationCarryover::make([])->validate()->execute();
    expect(carryoverAdjustments($this->employee))->toHaveCount(1);

    $this->travelTo(Carbon::create($this->year, 4, 2));
    ApplyVacationCarryover::make([])->validate()->execute();
    ApplyVacationCarryover::make([])->validate()->execute();

    $adjustments = carryoverAdjustments($this->employee);

    expect($adjustments)->toHaveCount(2)
        ->and($adjustments->last()->amount)->toEqual(-3)
        ->and($adjustments->last()->effective_date->toDateString())->toBe($this->year . '-04-01')
        ->and($this->employee->fresh()->getVacationDaysBalance(now()))->toEqual(30);
});

test('employees without a carryover rule keep their balance', function (): void {
    $this->employee->update(['vacation_carryover_rule_id' => null]);
    bookVacationDays($this->employee, 22, Carbon::create($this->year - 1, 6));
    $this->travelTo(Carbon::create($this->year, 1, 2));

    ApplyVacationCarryover::make([])->validate()->execute();

    expect(carryoverAdjustments($this->employee))->toBeEmpty();
});

test('the command applies the carryover', function (): void {
    bookVacationDays($this->employee, 22, Carbon::create($this->year - 1, 6));
    $this->travelTo(Carbon::create($this->year, 1, 2));

    $this->artisan('flux:apply-vacation-carryover')->assertSuccessful();

    expect(carryoverAdjustments($this->employee)->first()?->amount)->toEqual(5);
});

test('a carryover booked by hand during the year is not booked again and expires', function (): void {
    bookVacationDays($this->employee, 22, Carbon::create($this->year - 1, 6));
    app(EmployeeBalanceAdjustment::class)->create([
        'employee_id' => $this->employee->getKey(),
        'type' => EmployeeBalanceAdjustmentTypeEnum::VacationCarryover,
        'reason' => EmployeeBalanceAdjustmentReasonEnum::Carryover,
        'amount' => 4,
        'effective_date' => Carbon::create($this->year, 1, 15),
    ]);

    $this->travelTo(Carbon::create($this->year, 4, 2));
    ApplyVacationCarryover::make([])->validate()->execute();

    $adjustments = carryoverAdjustments($this->employee);

    expect($adjustments)->toHaveCount(2)
        ->and($adjustments->last()->amount)->toEqual(-4)
        ->and($adjustments->last()->effective_date->toDateString())->toBe($this->year . '-04-01');
});

test('a deleted carryover booking does not block the carryover', function (): void {
    bookVacationDays($this->employee, 22, Carbon::create($this->year - 1, 6));
    app(EmployeeBalanceAdjustment::class)->create([
        'employee_id' => $this->employee->getKey(),
        'type' => EmployeeBalanceAdjustmentTypeEnum::VacationCarryover,
        'reason' => EmployeeBalanceAdjustmentReasonEnum::Carryover,
        'amount' => 2,
        'effective_date' => Carbon::create($this->year, 1, 15),
    ])->delete();

    $this->travelTo(Carbon::create($this->year, 1, 20));
    ApplyVacationCarryover::make([])->validate()->execute();

    $adjustments = carryoverAdjustments($this->employee);

    expect($adjustments)->toHaveCount(1)
        ->and($adjustments->first()->amount)->toEqual(5)
        ->and($adjustments->first()->effective_date->toDateString())->toBe($this->year . '-01-01');
});

test('a carryover set to zero is not booked again', function (): void {
    bookVacationDays($this->employee, 22, Carbon::create($this->year - 1, 6));
    $this->travelTo(Carbon::create($this->year, 1, 2));
    ApplyVacationCarryover::make([])->validate()->execute();

    carryoverAdjustments($this->employee)->first()->update(['amount' => 0]);

    $this->travelTo(Carbon::create($this->year, 4, 2));
    ApplyVacationCarryover::make([])->validate()->execute();

    expect(carryoverAdjustments($this->employee))->toHaveCount(1)
        ->and(carryoverAdjustments($this->employee)->first()->amount)->toEqual(0);
});

test('the expiry is booked on the day after the expiry date in the display timezone', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);
    bookVacationDays($this->employee, 22, Carbon::create($this->year - 1, 6));
    $this->travelTo(Carbon::create($this->year, 1, 2));
    ApplyVacationCarryover::make([])->validate()->execute();

    $this->travelTo(Carbon::create($this->year, 4, 1, 0, 30, 0, 'Europe/Berlin'));
    ApplyVacationCarryover::make([])->validate()->execute();

    expect(carryoverAdjustments($this->employee))->toHaveCount(2);
});

test('automatic bookings carry a description', function (): void {
    bookVacationDays($this->employee, 22, Carbon::create($this->year - 1, 6));
    $this->travelTo(Carbon::create($this->year, 4, 2));

    ApplyVacationCarryover::make([])->validate()->execute();

    expect(carryoverAdjustments($this->employee)->pluck('description')->all())
        ->toBe([__('Automatic carryover'), __('Automatic carryover expiry')]);
});
