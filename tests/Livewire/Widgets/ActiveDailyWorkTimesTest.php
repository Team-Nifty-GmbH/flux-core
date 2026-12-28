<?php

use FluxErp\Livewire\Widgets\ActiveDailyWorkTimes;
use FluxErp\Models\WorkTime;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(ActiveDailyWorkTimes::class)
        ->assertOk();
});

test('shows worked time since start with pauses deducted', function (): void {
    $this->travelTo('2026-12-02 01:00:00');

    $dailyWorkTime = app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'started_at' => '2026-12-01 21:00:00',
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
    ]);

    app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'parent_id' => $dailyWorkTime->getKey(),
        'started_at' => '2026-12-01 22:00:00',
        'ended_at' => '2026-12-01 22:30:00',
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => true,
    ]);

    app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'parent_id' => $dailyWorkTime->getKey(),
        'started_at' => '2026-12-02 00:50:00',
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => false,
    ]);

    $items = Livewire::test(ActiveDailyWorkTimes::class)
        ->assertOk()
        ->get('items');

    expect($items)->toHaveCount(1)
        ->and($items[0]['subLabel'])->toContain(e(__(':time h worked', ['time' => '3:20'])))
        // the running pause stops the clock in the browser
        ->and($items[0]['subLabel'])->toContain('if (! false) return;');
});

test('counts overlapping pauses once and keeps counting without a running pause', function (): void {
    $this->travelTo('2026-12-02 12:00:00');

    $dailyWorkTime = app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'started_at' => '2026-12-02 08:00:00',
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
    ]);

    foreach ([['09:00', '10:00'], ['09:30', '10:30']] as [$from, $to]) {
        app(WorkTime::class)->create([
            'user_id' => $this->user->getKey(),
            'parent_id' => $dailyWorkTime->getKey(),
            'started_at' => '2026-12-02 ' . $from . ':00',
            'ended_at' => '2026-12-02 ' . $to . ':00',
            'is_daily_work_time' => true,
            'is_pause' => true,
            'is_locked' => true,
        ]);
    }

    $subLabel = Livewire::test(ActiveDailyWorkTimes::class)->get('items')[0]['subLabel'];

    expect($subLabel)->toContain(e(__(':time h worked', ['time' => '2:30'])))
        ->and($subLabel)->toContain('if (! true) return;');
});

test('does not list an ended but unlocked work day as running', function (): void {
    app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'started_at' => now()->subDay()->setTime(8, 0),
        'ended_at' => now()->subDay()->setTime(16, 0),
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
    ]);

    expect(Livewire::test(ActiveDailyWorkTimes::class)->get('items'))->toBeEmpty();
});

test('does not show an ended but unlocked pause as running', function (): void {
    $this->travelTo('2026-12-02 12:00:00');

    $dailyWorkTime = app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'started_at' => '2026-12-02 08:00:00',
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
    ]);

    app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'parent_id' => $dailyWorkTime->getKey(),
        'started_at' => '2026-12-02 09:00:00',
        'ended_at' => '2026-12-02 09:30:00',
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => false,
    ]);

    $items = Livewire::test(ActiveDailyWorkTimes::class)->get('items');

    expect($items)->toHaveCount(1)
        ->and($items[0]['label'])->not->toContain('bg-amber-400');
});
