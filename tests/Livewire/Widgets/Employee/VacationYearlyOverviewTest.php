<?php

use Carbon\Carbon;
use FluxErp\Enums\EmployeeBalanceAdjustmentReasonEnum;
use FluxErp\Enums\EmployeeBalanceAdjustmentTypeEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Livewire\Widgets\Employee\VacationYearlyOverview;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeBalanceAdjustment;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTimeModel;
use Livewire\Livewire;

test('renders successfully', function (): void {
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'employment_date' => now()->subYear(),
        'is_active' => true,
    ]);

    Livewire::test(VacationYearlyOverview::class, ['employeeId' => $employee->getKey()])
        ->assertOk();
});

test('remaining days match the vacation balance for carried over days', function (
    array $adjustments,
    string $carryover,
    string $expired,
    string $remaining
): void {
    $this->travelTo(Carbon::create(2027, 6));

    $workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 24,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);

    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'employment_date' => Carbon::create(2026),
        'is_active' => true,
    ]);

    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $employee->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
        'valid_from' => Carbon::create(2026),
        'annual_vacation_days' => 24,
    ]);

    foreach ($adjustments as $date => $amount) {
        app(EmployeeBalanceAdjustment::class)->create([
            'employee_id' => $employee->getKey(),
            'type' => EmployeeBalanceAdjustmentTypeEnum::VacationCarryover,
            'amount' => $amount,
            'effective_date' => $date,
            'reason' => EmployeeBalanceAdjustmentReasonEnum::Carryover,
        ]);
    }

    $year = data_get(
        Livewire::test(VacationYearlyOverview::class, ['employeeId' => $employee->getKey()])
            ->get('yearlyData'),
        0
    );

    expect($year['carryover_days'])->toBe($carryover)
        ->and($year['expired_carryover_days'])->toBe($expired)
        ->and($year['remaining_days'])->toBe($remaining)
        ->and((float) $remaining)->toEqual((float) $employee->getVacationDaysBalance(now()));
})->with([
    'overdrawn balance' => [['2027-01-01' => -4], '-4.0', '0.0', '20.00'],
    'remaining days' => [['2027-01-01' => 5], '5.0', '0.0', '29.00'],
    'expired days' => [['2027-01-01' => 5, '2027-04-01' => -3], '5.0', '-3.0', '26.00'],
]);
