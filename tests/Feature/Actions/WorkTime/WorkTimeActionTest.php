<?php

use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\WorkTime\CreateLockedWorkTime;
use FluxErp\Actions\WorkTime\CreateWorkTime;
use FluxErp\Actions\WorkTime\DeleteWorkTime;
use FluxErp\Actions\WorkTime\UpdateLockedWorkTime;
use FluxErp\Actions\WorkTime\UpdateWorkTime;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Models\Task;
use FluxErp\Models\Ticket;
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

test('editing or moving a locked work time keeps the task cost in step', function (): void {
    $this->user->update(['cost_per_hour' => 60]);
    $task = Task::factory()->create(['total_cost' => 0]);

    $wt = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'trackable_type' => $task->getMorphClass(),
        'trackable_id' => $task->getKey(),
        'name' => 'Development',
        'started_at' => '2026-04-05 08:00:00',
        'ended_at' => '2026-04-05 09:00:00',
        'is_locked' => true,
    ])->validate()->execute();

    expect($task->refresh()->total_cost)->toEqual(60)
        ->and(WorkTime::query()->whereKey($wt->getKey())->first()->model?->is($task))->toBeTrue();

    UpdateLockedWorkTime::make([
        'id' => $wt->getKey(),
        'description' => 'Changed',
    ])->validate()->execute();

    expect($task->refresh()->total_cost)->toEqual(60);

    UpdateLockedWorkTime::make([
        'id' => $wt->getKey(),
        'started_at' => '2026-04-05 08:00:00',
        'ended_at' => '2026-04-05 10:00:00',
    ])->validate()->execute();

    expect($task->refresh()->total_cost)->toEqual(120);

    $otherTask = Task::factory()->create(['total_cost' => 0]);

    UpdateLockedWorkTime::make([
        'id' => $wt->getKey(),
        'trackable_type' => $otherTask->getMorphClass(),
        'trackable_id' => $otherTask->getKey(),
    ])->validate()->execute();

    expect($task->refresh()->total_cost)->toEqual(0)
        ->and($otherTask->refresh()->total_cost)->toEqual(120);

    UpdateLockedWorkTime::make([
        'id' => $wt->getKey(),
        'ended_at' => null,
    ])->validate()->execute();

    expect($otherTask->refresh()->total_cost)->toEqual(0);
});

test('locking a running work time books its cost on the task', function (): void {
    $this->user->update(['cost_per_hour' => 60]);
    $task = Task::factory()->create(['total_cost' => 0]);

    $wt = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'trackable_type' => $task->getMorphClass(),
        'trackable_id' => $task->getKey(),
        'name' => 'Development',
        'started_at' => '2026-04-05 08:00:00',
    ])->validate()->execute();

    expect($task->refresh()->total_cost)->toEqual(0);

    UpdateWorkTime::make([
        'id' => $wt->getKey(),
        'ended_at' => '2026-04-05 09:30:00',
        'is_locked' => true,
    ])->validate()->execute();

    expect($task->refresh()->total_cost)->toEqual(90);
});

test('deleting a locked work time removes its cost from the ticket', function (): void {
    $this->user->update(['cost_per_hour' => 60]);
    $ticket = Ticket::factory()->create([
        'authenticatable_type' => $this->user->getMorphClass(),
        'authenticatable_id' => $this->user->getKey(),
        'total_cost' => 0,
    ]);

    $keep = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'trackable_type' => $ticket->getMorphClass(),
        'trackable_id' => $ticket->getKey(),
        'name' => 'Support',
        'started_at' => '2026-04-05 08:00:00',
        'ended_at' => '2026-04-05 09:00:00',
        'is_locked' => true,
    ])->validate()->execute();
    $remove = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'trackable_type' => $ticket->getMorphClass(),
        'trackable_id' => $ticket->getKey(),
        'name' => 'Support',
        'started_at' => '2026-04-05 10:00:00',
        'ended_at' => '2026-04-05 10:30:00',
        'is_locked' => true,
    ])->validate()->execute();

    expect($ticket->refresh()->total_cost)->toEqual(90);

    DeleteWorkTime::make(['id' => $remove->getKey()])->validate()->execute();

    expect($ticket->refresh()->total_cost)->toEqual(60)
        ->and($keep->fresh()->trashed())->toBeFalse();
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

test('restoring a locked work time books its cost on the task again', function (): void {
    $this->user->update(['cost_per_hour' => 60]);
    $task = Task::factory()->create(['total_cost' => 0]);

    $wt = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'trackable_type' => $task->getMorphClass(),
        'trackable_id' => $task->getKey(),
        'name' => 'Development',
        'started_at' => '2026-04-05 08:00:00',
        'ended_at' => '2026-04-05 09:00:00',
        'is_locked' => true,
    ])->validate()->execute();

    DeleteWorkTime::make(['id' => $wt->getKey()])->validate()->execute();

    expect($task->refresh()->total_cost)->toEqual(0);

    WorkTime::query()->withTrashed()->whereKey($wt->getKey())->first()->restore();

    expect($task->refresh()->total_cost)->toEqual(60);
});

test('correcting a work time keeps the old and new times in the activity log', function (): void {
    $wt = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'name' => 'Shift',
        'started_at' => '2026-04-05 08:00:00',
        'ended_at' => '2026-04-05 16:00:00',
    ])->validate()->execute();

    UpdateLockedWorkTime::make([
        'id' => $wt->getKey(),
        'started_at' => '2026-04-05 07:30:00',
        'ended_at' => '2026-04-05 16:00:00',
    ])->validate()->execute();

    $activity = Spatie\Activitylog\Models\Activity::query()
        ->where('subject_type', morph_alias(WorkTime::class))
        ->where('subject_id', $wt->getKey())
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->attribute_changes['old']['started_at'])->toStartWith('2026-04-05T08:00:00')
        ->and($activity->attribute_changes['attributes']['started_at'])->toStartWith('2026-04-05T07:30:00');
});

test('a work time booked for an employee without user stays with that employee', function (): void {
    $employee = CreateEmployee::make([
        'firstname' => 'Alex',
        'lastname' => 'Sample',
        'employment_date' => '2025-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => CreateWorkTimeModel::make([
            'name' => 'Standard',
            'cycle_weeks' => 1,
            'weekly_hours' => 40,
            'annual_vacation_days' => 30,
            'overtime_compensation' => 'payment',
            'is_active' => true,
        ])->validate()->execute()->getKey(),
    ])->validate()->execute();

    // The logged in user books the work time of an employee who has no login.
    $wt = CreateLockedWorkTime::make([
        'employee_id' => $employee->getKey(),
        'started_at' => '2026-04-05 08:00:00',
        'ended_at' => '2026-04-05 16:00:00',
        'is_daily_work_time' => true,
    ])->validate()->execute();

    expect($wt->refresh())
        ->employee_id->toBe($employee->getKey())
        ->user_id->toBeNull();
});

test('a work time without user and employee still defaults to the authenticated user', function (): void {
    $wt = CreateWorkTime::make([
        'started_at' => '2026-04-05 08:00:00',
        'is_daily_work_time' => true,
    ])->execute();

    expect($wt->refresh()->user_id)->toBe($this->user->getKey());
});

test('locking the daily work time of an employee without user leaves other employees without user running', function (): void {
    $workTimeModelId = CreateWorkTimeModel::make([
        'name' => 'Standard',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'is_active' => true,
    ])->validate()->execute()->getKey();

    [$first, $second] = collect(['Alex', 'Robin'])
        ->map(fn (string $firstname) => CreateEmployee::make([
            'firstname' => $firstname,
            'lastname' => 'Sample',
            'employment_date' => '2025-01-01',
            'tenant_id' => $this->dbTenant->getKey(),
            'work_time_model_id' => $workTimeModelId,
        ])->validate()->execute());

    [$firstTime, $secondTime] = collect([$first, $second])
        ->map(fn ($employee) => WorkTime::query()->create([
            'employee_id' => $employee->getKey(),
            'started_at' => now()->subHours(2),
            'is_daily_work_time' => true,
            'is_locked' => false,
            'is_pause' => false,
        ]));

    UpdateWorkTime::make([
        'id' => $firstTime->getKey(),
        'ended_at' => now()->toDateTimeString(),
        'is_locked' => true,
    ])->validate()->execute();

    expect($secondTime->refresh())
        ->ended_at->toBeNull()
        ->is_locked->toBeFalse()
        ->and($firstTime->refresh()->is_locked)->toBeTrue();
});
