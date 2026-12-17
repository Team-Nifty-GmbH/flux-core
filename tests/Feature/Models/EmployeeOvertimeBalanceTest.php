<?php

use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Models\WorkTime;

beforeEach(function (): void {
    $workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Standard',
        'cycle_weeks' => 1,
        'weekly_hours' => 56,
        'work_days_per_week' => 7,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'is_active' => true,
    ])->validate()->execute();

    $this->employee = CreateEmployee::make([
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => now()->subMonth()->toDateString(),
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
    ])->validate()->execute();
});

test('a work time moved from a future date leaves no minus hours in the overtime balance', function (): void {
    $workTime = app(WorkTime::class)->create([
        'employee_id' => $this->employee->getKey(),
        'user_id' => $this->user->getKey(),
        'started_at' => now()->addDay()->setTime(7, 0),
        'ended_at' => now()->addDay()->setTime(17, 0),
        'is_daily_work_time' => true,
        'is_locked' => true,
    ]);

    $workTime->update([
        'started_at' => now()->subDay()->setTime(7, 0),
        'ended_at' => now()->subDay()->setTime(17, 0),
    ]);

    $yesterday = $this->employee->employeeDays()->whereDate('date', now()->subDay())->first();

    expect($yesterday)->not->toBeNull()
        ->and(bccomp($this->employee->refresh()->getCurrentOvertimeBalance(), $yesterday->plus_minus_overtime_hours))
        ->toBe(0);
});
