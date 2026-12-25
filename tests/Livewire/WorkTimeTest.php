<?php

use FluxErp\Livewire\WorkTime;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\Task;
use FluxErp\Models\WorkTime as WorkTimeModel;
use FluxErp\Models\WorkTimeType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

test('can open work time modal on start', function (): void {
    $task = Task::factory()->create([
        'name' => Str::uuid()->toString(),
        'description' => Str::uuid()->toString(),
    ]);

    $data = [
        'name' => $task->name,
        'description' => $task->description,
        'trackable_type' => $task->getMorphClass(),
        'trackable_id' => $task->getKey(),
    ];

    Livewire::test(WorkTime::class)
        ->call('toggleWorkDay', true)
        ->call('start', $data)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('workTime.name', $data['name'])
        ->assertSet('workTime.description', $data['description'])
        ->assertSet('workTime.trackable_type', $data['trackable_type'])
        ->assertSet('workTime.trackable_id', $data['trackable_id'])
        ->call('save')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertCount('activeWorkTimes', 1);
});

test('cant create billable task time without contact', function (): void {
    $workTimeType = WorkTimeType::factory()->create([
        'is_billable' => true,
    ]);

    Livewire::test(WorkTime::class)
        ->assertSet('activeWorkTimes', [])
        ->assertSet('dailyWorkTime.id', null)
        ->call('toggleWorkDay', true)
        ->assertOk()
        ->assertHasNoErrors()
        ->set('workTime.work_time_type_id', $workTimeType->getKey())
        ->set('workTime.is_billable', true)
        ->set('workTime.name', Str::uuid())
        ->call('save')
        ->assertOk()
        ->assertHasErrors(['workTime.contact_id'])
        ->assertCount('activeWorkTimes', 0);
});

test('create task time', function (): void {
    $component = Livewire::test(WorkTime::class)
        ->assertSet('activeWorkTimes', [])
        ->assertSet('dailyWorkTime.id', null)
        ->call('toggleWorkDay', true)
        ->assertOk()
        ->assertHasNoErrors()
        ->set('workTime', [
            'name' => $workTimeName = Str::uuid(),
        ])
        ->call('save')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertCount('activeWorkTimes', 1);

    $this->assertDatabaseHas(
        'work_times',
        [
            'user_id' => $this->user->getKey(),
            'name' => $workTimeName,
            'is_daily_work_time' => false,
            'is_pause' => false,
            'is_locked' => false,
        ]
    );

    $dbTaskTime = WorkTimeModel::query()
        ->where('name', $workTimeName)
        ->first();

    $this->travel(1)->hour();
    $component->call('pause', $dbTaskTime->getKey())
        ->assertOk()
        ->assertHasNoErrors()
        ->assertCount('activeWorkTimes', 1);

    $dbTaskTime->refresh();
    $totalTimeMs = (int) $dbTaskTime->started_at->diffInMilliseconds($dbTaskTime->ended_at, true);
    expect($dbTaskTime->ended_at)->not->toBeNull();
    expect($dbTaskTime->is_locked)->toBeFalse();
    expect($dbTaskTime->total_time_ms)->toEqual($totalTimeMs);
    expect($dbTaskTime->paused_time_ms)->toEqual(0);
    $dbPauseStartTime = $dbTaskTime->ended_at;

    $this->travel(1)->hour();
    $component->call('continue', $dbTaskTime->getKey())
        ->assertOk()
        ->assertHasNoErrors()
        ->assertCount('activeWorkTimes', 1);

    $dbTaskTime->refresh();

    expect($dbTaskTime->ended_at)->toBeNull();
    expect($dbTaskTime->is_locked)->toBeFalse();
    expect($dbTaskTime->total_time_ms)->toEqual($totalTimeMs);

    $expectedPausedTime = (int) $dbPauseStartTime->diffInMilliseconds(now(), true);
    expect($dbTaskTime->paused_time_ms)->toBeGreaterThan(0);
    expect($dbTaskTime->paused_time_ms)->toBeGreaterThanOrEqual($expectedPausedTime - 1000);
    expect($dbTaskTime->paused_time_ms)->toBeLessThanOrEqual($expectedPausedTime + 1000);

    $this->travel(1)->hour();

    $component->call('stop', $dbTaskTime->getKey())
        ->assertOk()
        ->assertHasNoErrors()
        ->assertCount('activeWorkTimes', 0);

    $dbTaskTime->refresh();

    expect($dbTaskTime->ended_at)->not->toBeNull();
    expect($dbTaskTime->is_locked)->toBeTrue();
    expect($dbTaskTime->total_time_ms)->toBeGreaterThan(0);
    expect($dbTaskTime->total_time_ms)->toBeLessThan($dbTaskTime->started_at->diffInMilliseconds($dbTaskTime->ended_at));
    expect($dbTaskTime->total_time_ms)->toEqual(bcsub(
        $dbTaskTime->started_at->diffInMilliseconds($dbTaskTime->ended_at),
        $dbTaskTime->paused_time_ms,
        0
    ));
});

test('pause daily work time', function (): void {
    $this->travelTo(now()->startOfDay()->addHours(8));
    $workTime = WorkTimeModel::factory()->create([
        'user_id' => $this->user->getKey(),
        'started_at' => $startedAt = now(),
        'ended_at' => null,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
    ]);

    $this->travel(4)->hours();
    $component = Livewire::test(WorkTime::class)
        ->assertOk()
        ->assertSet('dailyWorkTime.id', $workTime->getKey())
        ->assertSet('dailyWorkTime.user_id', $this->user->getKey())
        ->assertSet('dailyWorkTime.started_at', $startedAt->toISOString())
        ->assertSet('dailyWorkTime.ended_at', null)
        ->assertSet('dailyWorkTime.is_daily_work_time', true)
        ->call('togglePauseWorkDay', true)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertNotSet('dailyWorkTimePause.id', null)
        ->assertSet('dailyWorkTimePause.user_id', $this->user->getKey())
        ->assertNotSet('dailyWorkTimePause.started_at', null)
        ->assertSet('dailyWorkTimePause.ended_at', null)
        ->assertSet('dailyWorkTimePause.is_daily_work_time', true)
        ->assertSet('dailyWorkTimePause.is_pause', true);

    $pauseStartedAt = $component->get('dailyWorkTimePause.started_at');
    $dbPauseWorkTimeId = $component->get('dailyWorkTimePause.id');

    $this->travel(1)->hour();
    $pauseEndedAt = now()->toDateTimeString();
    $component->call('togglePauseWorkDay', false)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('dailyWorkTimePause.id', null);

    $dbPauseWorkTime = WorkTimeModel::query()
        ->whereKey($dbPauseWorkTimeId)
        ->first();

    expect($dbPauseWorkTime)->not->toBeNull();
    expect($dbPauseWorkTime->user_id)->toEqual($this->user->getKey());
    expect($dbPauseWorkTime->started_at)->toEqual(Carbon::parse($pauseStartedAt));
    expect($dbPauseWorkTime->ended_at)->toEqual($pauseEndedAt);
    expect($dbPauseWorkTime->is_locked)->toBeTrue();
    expect($dbPauseWorkTime->is_daily_work_time)->toBeTrue();
    expect($dbPauseWorkTime->is_pause)->toBeTrue();
    expect($dbPauseWorkTime->total_time_ms)->toBeLessThan(0);

    expect($dbPauseWorkTime->total_time_ms)->toEqual(Carbon::parse($pauseEndedAt)->diffInMilliseconds($pauseStartedAt));
});

test('pause daily work time does not close employee day', function (): void {
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    $this->travelTo(now()->startOfDay()->addHours(8));
    $workTime = WorkTimeModel::factory()->create([
        'employee_id' => $employee->getKey(),
        'user_id' => $this->user->getKey(),
        'started_at' => $startedAt = now(),
        'ended_at' => null,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
    ]);

    $this->travel(4)->hours();
    $component = Livewire::test(WorkTime::class)
        ->assertOk()
        ->assertSet('dailyWorkTime.id', $workTime->getKey())
        ->assertSet('dailyWorkTime.user_id', $this->user->getKey())
        ->assertSet('dailyWorkTime.started_at', $startedAt->toISOString())
        ->assertSet('dailyWorkTime.ended_at', null)
        ->assertSet('dailyWorkTime.is_daily_work_time', true)
        ->call('togglePauseWorkDay', true)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertNotSet('dailyWorkTimePause.id', null)
        ->assertSet('dailyWorkTimePause.user_id', $this->user->getKey())
        ->assertNotSet('dailyWorkTimePause.started_at', null)
        ->assertSet('dailyWorkTimePause.ended_at', null)
        ->assertSet('dailyWorkTimePause.is_daily_work_time', true)
        ->assertSet('dailyWorkTimePause.is_pause', true);

    $pauseStartedAt = $component->get('dailyWorkTimePause.started_at');
    $dbPauseWorkTimeId = $component->get('dailyWorkTimePause.id');

    $this->travel(1)->hour();
    $pauseEndedAt = now()->toDateTimeString();
    $component->call('togglePauseWorkDay', false)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('dailyWorkTimePause.id', null);

    $dbPauseWorkTime = WorkTimeModel::query()
        ->whereKey($dbPauseWorkTimeId)
        ->first();

    expect($dbPauseWorkTime)->not->toBeNull();
    expect($dbPauseWorkTime->employee_id)->toEqual($employee->getKey());
    expect($dbPauseWorkTime->user_id)->toEqual($this->user->getKey());
    expect($dbPauseWorkTime->started_at)->toEqual(Carbon::parse($pauseStartedAt));
    expect($dbPauseWorkTime->ended_at)->toEqual($pauseEndedAt);
    expect($dbPauseWorkTime->is_locked)->toBeTrue();
    expect($dbPauseWorkTime->is_daily_work_time)->toBeTrue();
    expect($dbPauseWorkTime->is_pause)->toBeTrue();
    expect($dbPauseWorkTime->total_time_ms)->toBeLessThan(0);
    expect($dbPauseWorkTime->total_time_ms)->toEqual(Carbon::parse($pauseEndedAt)->diffInMilliseconds($pauseStartedAt));
    expect(EmployeeDay::query()->where('employee_id', $employee->getKey())->exists())->toBeFalse();
});

test('renders successfully', function (): void {
    Livewire::test(WorkTime::class)
        ->assertOk();
});

test('toggle daily work time', function (): void {
    $component = Livewire::test(WorkTime::class)
        ->call('toggleWorkDay', true)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertNotSet('dailyWorkTime.id', null)
        ->assertSet('dailyWorkTime.user_id', $this->user->getKey())
        ->assertSet('dailyWorkTime.is_daily_work_time', true)
        ->assertSet('dailyWorkTime.is_pause', false);

    $this->assertDatabaseHas(
        'work_times',
        [
            'user_id' => $this->user->getKey(),
            'started_at' => $startedAt = $component->get('dailyWorkTime.started_at'),
            'ended_at' => null,
            'is_locked' => false,
            'is_daily_work_time' => true,
            'is_pause' => false,
        ]
    );

    $dailyWorkTimeId = $component->get('dailyWorkTime.id');

    $this->travel(8)->hours();
    $component->call('toggleWorkDay', false)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('dailyWorkTime.id', null)
        ->assertSet('dailyWorkTime.started_at', null)
        ->assertSet('dailyWorkTime.ended_at', null)
        ->assertSet('activeWorkTimes', []);

    $dbDailyWorkTime = WorkTimeModel::query()
        ->whereKey($dailyWorkTimeId)
        ->first();

    expect($dbDailyWorkTime)->not->toBeNull();
    expect($dbDailyWorkTime->user_id)->toEqual($this->user->getKey());
    expect($dbDailyWorkTime->started_at)->toEqual(Carbon::parse($startedAt));
    expect($dbDailyWorkTime->ended_at)->toEqual(now()->toDateTimeString());
    expect($dbDailyWorkTime->is_locked)->toBeTrue();
    expect($dbDailyWorkTime->is_daily_work_time)->toBeTrue();
    expect($dbDailyWorkTime->is_pause)->toBeFalse();
    expect($dbDailyWorkTime->total_time_ms)->toBeGreaterThan(0);

    expect(bcround($dbDailyWorkTime->total_time_ms, 0))->toEqual(bcround($dbDailyWorkTime->started_at->diffInMilliseconds($dbDailyWorkTime->ended_at), 0));
});

test('cannot start a second daily pause while one is still running', function (): void {
    $workTime = WorkTimeModel::factory()->create([
        'user_id' => $this->user->getKey(),
        'started_at' => now()->subHours(2),
        'ended_at' => null,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
    ]);

    $component = Livewire::test(WorkTime::class)
        ->assertSet('dailyWorkTime.id', $workTime->getKey())
        ->assertSet('dailyWorkTimePause.id', null);

    $runningPause = WorkTimeModel::factory()->create([
        'user_id' => $this->user->getKey(),
        'parent_id' => $workTime->getKey(),
        'started_at' => now()->subMinutes(5),
        'ended_at' => null,
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => false,
    ]);

    $component->call('togglePauseWorkDay', true)
        ->assertHasErrors('is_pause')
        ->assertToastNotification(type: 'error')
        ->assertSet('dailyWorkTimePause.id', $runningPause->getKey());

    expect(
        WorkTimeModel::query()
            ->where('user_id', $this->user->getKey())
            ->where('is_pause', true)
            ->where('is_locked', false)
            ->count()
    )->toBe(1);
});

test('an ended but unlocked work day and pause are not loaded as running', function (): void {
    $workDay = app(WorkTimeModel::class)->create([
        'user_id' => $this->user->getKey(),
        'started_at' => now()->subDay()->setTime(8, 0),
        'ended_at' => now()->subDay()->setTime(16, 0),
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
    ]);
    app(WorkTimeModel::class)->create([
        'user_id' => $this->user->getKey(),
        'parent_id' => $workDay->getKey(),
        'started_at' => now()->subDay()->setTime(12, 0),
        'ended_at' => now()->subDay()->setTime(12, 30),
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => false,
    ]);

    Livewire::test(WorkTime::class)
        ->assertSet('dailyWorkTime.id', null)
        ->assertSet('dailyWorkTimePause.id', null);
});
