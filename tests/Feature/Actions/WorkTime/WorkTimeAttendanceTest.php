<?php

use FluxErp\Actions\WorkTime\CreateWorkTime;
use FluxErp\Actions\WorkTime\UpdateWorkTime;
use FluxErp\Livewire\WorkTime as WorkTimeComponent;
use FluxErp\Models\Permission;
use FluxErp\Models\WorkTime;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-02 10:00:00');

    Permission::findOrCreate('action.locked_work_time.create', 'sanctum');

    $this->lockedCreatePermission = Permission::findOrCreate('action.locked_work_time.create', 'web');
    Permission::findOrCreate('action.locked_work_time.update', 'sanctum');
    $this->lockedUpdatePermission = Permission::findOrCreate('action.locked_work_time.update', 'web');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('a new daily work time starts now and keeps running', function (): void {
    $workTime = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'is_daily_work_time' => true,
        'is_locked' => true,
        'started_at' => '2026-12-01 05:00:00',
        'ended_at' => '2026-12-01 21:00:00',
    ])->validate()->execute();

    expect($workTime->started_at->toDateTimeString())->toBe('2026-12-02 10:00:00')
        ->and($workTime->ended_at)->toBeNull()
        ->and($workTime->is_locked)->toBeFalse();
});

test('a second running daily work time is refused', function (): void {
    CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'is_daily_work_time' => true,
    ])->validate()->execute();

    expect(fn () => CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'is_daily_work_time' => true,
    ])->validate())->toThrow(ValidationException::class);
});

test('a daily work time can not end in the future', function (): void {
    $workTime = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'is_daily_work_time' => true,
    ])->validate()->execute();

    expect(fn () => UpdateWorkTime::make([
        'id' => $workTime->getKey(),
        'ended_at' => '2026-12-02 23:59:59',
        'is_locked' => true,
    ])->validate())->toThrow(ValidationException::class);
});

test('a daily work time ending up to two minutes ahead ends now', function (): void {
    $workTime = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'is_daily_work_time' => true,
    ])->validate()->execute();

    $updated = UpdateWorkTime::make([
        'id' => $workTime->getKey(),
        'ended_at' => '2026-12-02 10:01:30',
        'is_locked' => true,
    ])->validate()->execute();

    expect($updated->ended_at->toDateTimeString())->toBe('2026-12-02 10:00:00');

    expect(fn () => UpdateWorkTime::make([
        'id' => $workTime->getKey(),
        'ended_at' => '2026-12-02 10:02:01',
        'is_locked' => true,
    ])->validate())->toThrow(ValidationException::class);
});

test('the locked work time permissions keep past and future times', function (): void {
    $this->user->givePermissionTo([$this->lockedCreatePermission, $this->lockedUpdatePermission]);

    $workTime = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'is_daily_work_time' => true,
        'started_at' => '2026-12-02 05:00:00',
    ])->validate()->execute();

    $updated = UpdateWorkTime::make([
        'id' => $workTime->getKey(),
        'ended_at' => '2026-12-02 11:00:00',
        'is_locked' => true,
    ])->validate()->execute();

    expect($updated->started_at->toDateTimeString())->toBe('2026-12-02 05:00:00')
        ->and($updated->ended_at->toDateTimeString())->toBe('2026-12-02 11:00:00');
});

test('starting a work time takes only the tracking fields', function (): void {
    Livewire::test(WorkTimeComponent::class)
        ->call('start', [
            'name' => 'Task',
            'started_at' => '2020-01-01 00:00:00',
            'ended_at' => '2020-01-01 23:00:00',
            'is_locked' => true,
            'is_daily_work_time' => true,
        ])
        ->assertSet('workTime.name', 'Task')
        ->assertSet('workTime.started_at', null)
        ->assertSet('workTime.ended_at', null)
        ->assertSet('workTime.is_locked', false)
        ->assertSet('workTime.is_daily_work_time', false);

    expect(WorkTime::query()->count())->toBe(0);
});
