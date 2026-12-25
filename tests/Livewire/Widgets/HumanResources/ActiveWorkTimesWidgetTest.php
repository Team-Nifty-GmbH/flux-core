<?php

use FluxErp\Livewire\Widgets\HumanResources\ActiveWorkTimesWidget;
use FluxErp\Models\WorkTime;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(ActiveWorkTimesWidget::class)
        ->assertOk();
});

test('shows active unlocked work times', function (): void {
    app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'started_at' => now()->subHours(2),
        'ended_at' => null,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
        'total_time_ms' => 0,
        'paused_time_ms' => 0,
    ]);

    $component = Livewire::test(ActiveWorkTimesWidget::class)
        ->assertOk();

    $items = $component->get('items');

    expect($items)->toHaveCount(1)
        ->and($items[0]['label'])->toContain($this->user->name);
});

test('excludes locked work times', function (): void {
    app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'started_at' => now()->subHours(8),
        'ended_at' => now(),
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => true,
        'total_time_ms' => 28800000,
        'paused_time_ms' => 0,
    ]);

    $component = Livewire::test(ActiveWorkTimesWidget::class)
        ->assertOk();

    expect($component->get('items'))->toBeEmpty();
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

    $items = Livewire::test(ActiveWorkTimesWidget::class)
        ->assertOk()
        ->get('items');

    expect($items)->toHaveCount(1)
        ->and($items[0]['subLabel'])->toContain(e(__(':time h worked', ['time' => '3:20'])))
        // the running pause stops the clock in the browser
        ->and($items[0]['subLabel'])->toContain('if (! false) return;');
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

    expect(Livewire::test(ActiveWorkTimesWidget::class)->get('items'))->toBeEmpty();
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

    $items = Livewire::test(ActiveWorkTimesWidget::class)->get('items');

    expect($items)->toHaveCount(1)
        ->and($items[0]['label'])->not->toContain('bg-amber-400');
});
