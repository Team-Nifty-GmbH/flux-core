<?php

use FluxErp\Actions\WorkTime\CreateWorkTime;
use FluxErp\Actions\WorkTime\DeleteWorkTime;
use FluxErp\Actions\WorkTime\UpdateWorkTime;
use FluxErp\Models\WorkTime;

test('create work time with time range', function (): void {
    $wt = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'name' => 'Development',
        'started_at' => '2026-04-05 08:00:00',
        'ended_at' => '2026-04-05 16:00:00',
    ])->validate()->execute();

    expect($wt)->toBeInstanceOf(WorkTime::class);
});

test('create daily work time', function (): void {
    $wt = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'is_daily_work_time' => true,
    ])->validate()->execute();

    expect($wt->is_daily_work_time)->toBeTruthy();
});

test('update work time', function (): void {
    $wt = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'name' => 'Original',
        'started_at' => '2026-04-05 09:00:00',
        'ended_at' => '2026-04-05 17:00:00',
    ])->validate()->execute();

    $updated = UpdateWorkTime::make([
        'id' => $wt->getKey(),
        'description' => 'Updated description',
        'is_locked' => false,
    ])->validate()->execute();

    expect($updated->description)->toBe('Updated description');
});

test('delete work time', function (): void {
    $wt = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'name' => 'Temp',
        'started_at' => '2026-04-05 10:00:00',
        'ended_at' => '2026-04-05 11:00:00',
    ])->validate()->execute();

    expect(DeleteWorkTime::make(['id' => $wt->getKey()])
        ->validate()->execute())->toBeTrue();
});

test('delete daily work time deletes its pauses and detaches its bookings', function (): void {
    $day = WorkTime::factory()->create([
        'user_id' => $this->user->getKey(),
        'started_at' => '2026-04-06 08:00:00',
        'ended_at' => '2026-04-06 17:00:00',
        'is_daily_work_time' => true,
        'is_locked' => true,
    ]);
    $pause = WorkTime::factory()->create([
        'user_id' => $this->user->getKey(),
        'parent_id' => $day->getKey(),
        'started_at' => '2026-04-06 12:00:00',
        'ended_at' => '2026-04-06 12:30:00',
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => true,
    ]);
    $booking = WorkTime::factory()->create([
        'user_id' => $this->user->getKey(),
        'parent_id' => $day->getKey(),
        'started_at' => '2026-04-06 09:00:00',
        'ended_at' => '2026-04-06 10:00:00',
        'is_daily_work_time' => false,
        'is_pause' => false,
        'is_locked' => true,
    ]);

    expect(DeleteWorkTime::make(['id' => $day->getKey()])->validate()->execute())->toBeTrue();

    $this->assertSoftDeleted('work_times', ['id' => $day->getKey()]);
    $this->assertSoftDeleted('work_times', ['id' => $pause->getKey()]);
    $this->assertNotSoftDeleted('work_times', ['id' => $booking->getKey()]);
    expect($booking->fresh()->parent_id)->toBeNull()
        ->and(WorkTime::query()->withTrashed()->whereKey($pause->getKey())->value('parent_id'))
        ->toBe($day->getKey());
});
