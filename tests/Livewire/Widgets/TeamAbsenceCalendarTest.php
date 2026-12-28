<?php

use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Livewire\Widgets\TeamAbsenceCalendar;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Employee;
use FluxErp\Models\Permission;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTimeModel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-10 10:00:00');

    $this->absenceRequestsPermission = Permission::findOrCreate(
        route_to_permission('human-resources.absence-requests', false),
        'web'
    );

    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Sick leave',
        'code' => 'SCK',
        'color' => '#ab1234',
        'employee_can_create' => EmployeeCanCreateEnum::No,
        'affects_sick_leave' => true,
        'affects_overtime' => false,
        'affects_vacation' => false,
        'is_active' => true,
    ]);

    $this->colleague = $colleague = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Col',
        'lastname' => 'League',
        'employment_date' => '2020-01-01',
        'is_active' => true,
    ]);

    $workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 24,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);

    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $colleague->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
        'valid_from' => now()->subYear(),
        'valid_until' => null,
        'annual_vacation_days' => 24,
    ]);

    foreach ([
        ['2026-12-14', AbsenceRequestStateEnum::Approved],
        ['2026-12-17', AbsenceRequestStateEnum::Pending],
    ] as [$date, $state]) {
        app(AbsenceRequest::class)
            ->forceFill([
                'uuid' => Str::uuid()->toString(),
                'employee_id' => $colleague->getKey(),
                'absence_type_id' => $absenceType->getKey(),
                'start_date' => $date,
                'end_date' => $date,
                'day_part' => AbsenceRequestDayPartEnum::FullDay,
                'state' => $state,
                'days_requested' => 1,
                'work_hours_affected' => 8,
                'work_days_affected' => 1,
            ])
            ->saveQuietly();
    }
});

function colleagueDays(array $departments, int $employeeId): array
{
    return collect($departments)
        ->flatMap(fn (array $department): array => $department['employees'])
        ->firstWhere('id', $employeeId)['days'] ?? [];
}

afterEach(function (): void {
    Carbon::setTestNow();
});

test('shows absences of colleagues without their type outside human resources', function (): void {
    $component = Livewire::test(TeamAbsenceCalendar::class)->assertOk();

    $days = colleagueDays($component->get('departments'), $this->colleague->getKey());
    $data = json_encode([$component->get('departments'), $component->get('absenceTypes')]);

    expect($days)->toHaveKey('2026-12-14')
        ->not->toHaveKey('2026-12-17')
        ->and($data)->not->toContain('Sick leave')
        ->not->toContain('#ab1234');
});

test('shows the absence type to users who may open the absence requests', function (): void {
    $this->user->givePermissionTo($this->absenceRequestsPermission);

    $component = Livewire::test(TeamAbsenceCalendar::class)->assertOk();

    $days = colleagueDays($component->get('departments'), $this->colleague->getKey());

    expect($days)
        ->toHaveKey('2026-12-14')
        ->toHaveKey('2026-12-17')
        ->and($days['2026-12-14']['name'])->toBe('Sick leave');
});
