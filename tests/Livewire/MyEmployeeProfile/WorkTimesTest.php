<?php

use FluxErp\Actions\WorkTime\UpdateLockedWorkTime;
use FluxErp\Livewire\MyEmployeeProfile\MyEmployeeProfile;
use FluxErp\Livewire\MyEmployeeProfile\WorkTimes;
use FluxErp\Models\Employee;
use FluxErp\Models\User;
use FluxErp\Models\WorkTime;
use FluxErp\Settings\CoreSettings;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-10 18:00:00');
    config(['flux.display_timezone' => 'Europe/Berlin']);

    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    $this->manager = User::factory()->create(['firstname' => 'Mona', 'lastname' => '<b>Manager</b>']);

    $this->showCorrections = function (bool $show = true): void {
        $settings = app(CoreSettings::class);
        $settings->show_work_time_corrections = $show;
        $settings->save();
    };

    $this->clock = function (array $attributes = []): WorkTime {
        $workTime = app(WorkTime::class)->create(array_merge([
            'employee_id' => $this->employee->getKey(),
            'user_id' => $this->user->getKey(),
            'started_at' => '2026-12-10 07:02:40',
            'is_daily_work_time' => true,
            'is_locked' => false,
        ], $attributes));
        $workTime->update(['ended_at' => '2026-12-10 15:31:10', 'is_locked' => true]);

        return $workTime;
    };

    $this->correct = function (WorkTime $workTime, array $data): void {
        $this->actingAs($this->manager);
        UpdateLockedWorkTime::make(array_merge(['id' => $workTime->getKey()], $data))
            ->validate()
            ->execute();
        $this->actingAs($this->user);
    };

    $this->rows = fn (): array => data_get(
        Livewire::test(WorkTimes::class)->assertOk()->instance()->getDataForTesting(),
        'data'
    ) ?? [];
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('the tab is offered only when the setting is on', function (): void {
    $components = fn (): array => array_column(app(MyEmployeeProfile::class)->getTabs(), 'component');

    expect($components())->not->toContain('my-employee-profile.work-times');

    ($this->showCorrections)();

    expect($components())->toContain('my-employee-profile.work-times');
});

test('returns no work times while the setting is off', function (): void {
    ($this->clock)();

    expect(($this->rows)())->toBeEmpty();

    ($this->showCorrections)();

    expect(($this->rows)())->toHaveCount(1);
});

test('shows recorded and corrected time next to each other with who changed it and when', function (): void {
    ($this->showCorrections)();
    $workTime = ($this->clock)();
    ($this->correct)($workTime, [
        'started_at' => '2026-12-10 07:15:00',
        'ended_at' => '2026-12-10 15:31:00',
    ]);

    $row = ($this->rows)()[0];

    expect(data_get($row, 'recorded_started_at.display'))->toContain('8:02')
        ->and(data_get($row, 'started_at.display'))->toContain('8:15')
        ->and(data_get($row, 'recorded_ended_at.display'))->toContain('4:31')
        ->and(data_get($row, 'corrections.display'))
        ->toContain('Mona &lt;b&gt;Manager&lt;/b&gt;')
        ->toContain('7:00')
        ->toContain('8:02')
        ->toContain('8:15')
        ->not->toContain('<b>')
        ->not->toContain('4:31');
});

test('an untouched work time has no corrections', function (): void {
    ($this->showCorrections)();
    ($this->clock)();

    $row = ($this->rows)()[0];

    expect(data_get($row, 'recorded_ended_at.display'))->toContain('4:31')
        ->and(data_get($row, 'corrections.display', data_get($row, 'corrections')))->toBeEmpty();
});

test('a deleted work time stays visible with who deleted it', function (): void {
    ($this->showCorrections)();
    $workTime = ($this->clock)();
    $this->actingAs($this->manager);
    $workTime->delete();
    $this->actingAs($this->user);

    $row = ($this->rows)()[0];

    expect(data_get($row, 'recorded_started_at.display'))->toContain('8:02')
        ->and(data_get($row, 'started_at'))->toBeNull()
        ->and(data_get($row, 'corrections.display'))
        ->toContain('Mona')
        ->toContain('Entry deleted');
});

test('shows only the attendance of the own employee', function (): void {
    ($this->showCorrections)();
    $colleague = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Col',
        'lastname' => 'League',
        'is_active' => true,
    ]);
    $own = ($this->clock)();
    ($this->clock)(['employee_id' => $colleague->getKey(), 'user_id' => null]);
    ($this->clock)(['is_daily_work_time' => false]);

    expect(array_column(($this->rows)(), 'id'))->toBe([$own->getKey()]);
});

test('a user without an employee sees no work times', function (): void {
    ($this->showCorrections)();
    $withoutEmployee = ($this->clock)();
    WorkTime::query()->whereKey($withoutEmployee->getKey())->update(['employee_id' => null]);
    $this->actingAs($this->manager);

    expect(($this->rows)())->toBeEmpty();
});
