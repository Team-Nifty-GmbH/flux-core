<?php

use FluxErp\Actions\WorkTime\CreateWorkTime;
use FluxErp\Actions\WorkTime\UpdateWorkTime;
use FluxErp\Livewire\WorkTime as WorkTimeComponent;
use FluxErp\Models\Permission;
use FluxErp\Models\WorkTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
        'started_at' => '2026-12-02 09:59:30',
    ])->validate()->execute();

    expect($workTime->started_at->toDateTimeString())->toBe('2026-12-02 09:59:30')
        ->and($workTime->ended_at)->toBeNull()
        ->and($workTime->is_locked)->toBeFalse();
});

test('a daily work time booked afterwards is refused', function (array $data, string $field): void {
    expect(fn () => CreateWorkTime::make(array_merge([
        'user_id' => $this->user->getKey(),
        'is_daily_work_time' => true,
    ], $data))->validate())
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey($field));

    expect(WorkTime::query()->count())->toBe(0);
})->with([
    'start in the past' => [['started_at' => '2026-12-02 09:57:59'], 'started_at'],
    'with an end' => [
        ['started_at' => '2026-12-02 09:59:00', 'ended_at' => '2026-12-02 10:00:00'],
        'ended_at',
    ],
    'locked' => [['is_locked' => true], 'is_locked'],
]);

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

test('a pause that has already ended keeps its times when the work day is closed', function (): void {
    $workDay = WorkTime::factory()->create([
        'user_id' => $this->user->getKey(),
        'started_at' => '2026-12-02 06:00:00',
        'ended_at' => null,
        'paused_time_ms' => 0,
        'is_daily_work_time' => true,
        'is_locked' => false,
        'is_pause' => false,
    ]);
    $pause = WorkTime::factory()->create([
        'user_id' => $this->user->getKey(),
        'parent_id' => $workDay->getKey(),
        'started_at' => '2026-12-02 07:00:00',
        'ended_at' => '2026-12-02 07:30:00',
        'paused_time_ms' => 0,
        'is_daily_work_time' => true,
        'is_locked' => false,
        'is_pause' => true,
    ]);

    $closed = UpdateWorkTime::make([
        'id' => $workDay->getKey(),
        'ended_at' => '2026-12-02 10:00:00',
        'is_locked' => true,
    ])->validate()->execute();

    $pause = WorkTime::query()->whereKey($pause->getKey())->first();

    expect($closed->ended_at->toDateTimeString())->toBe('2026-12-02 10:00:00')
        ->and($pause)->not->toBeNull()
        ->and($pause->ended_at->toDateTimeString())->toBe('2026-12-02 07:30:00')
        ->and($pause->is_locked)->toBeTrue()
        ->and((int) $pause->total_time_ms)->toBe(-1800000);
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

test('stopping a work day closes a second open work day of the same user', function (): void {
    [$first, $second] = collect(['2026-12-02 08:00:00', '2026-12-02 09:00:00'])
        ->map(fn (string $startedAt) => WorkTime::query()->create([
            'user_id' => $this->user->getKey(),
            'started_at' => $startedAt,
            'is_daily_work_time' => true,
            'is_locked' => false,
            'is_pause' => false,
        ]));

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        if (++$queries > 500) {
            throw new RuntimeException('Too many queries while stopping a work day.');
        }
    });

    UpdateWorkTime::make([
        'id' => $first->getKey(),
        'ended_at' => '2026-12-02 10:00:00',
        'is_locked' => true,
    ])->validate()->execute();

    expect($first->refresh())
        ->is_locked->toBeTrue()
        ->ended_at->toDateTimeString()->toBe('2026-12-02 10:00:00')
        ->and($second->refresh())
        ->is_locked->toBeTrue()
        ->ended_at->toDateTimeString()->toBe('2026-12-02 10:00:00')
        ->total_time_ms->toEqual(3600000);
});

test('stopping a work day keeps the end of a work day that has ended before', function (): void {
    $ended = WorkTime::query()->create([
        'user_id' => $this->user->getKey(),
        'started_at' => '2026-12-01 08:00:00',
        'ended_at' => '2026-12-01 16:00:00',
        'is_daily_work_time' => true,
        'is_locked' => false,
        'is_pause' => false,
    ]);

    $running = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'is_daily_work_time' => true,
    ])->validate()->execute();

    UpdateWorkTime::make([
        'id' => $running->getKey(),
        'ended_at' => '2026-12-02 10:00:00',
        'is_locked' => true,
    ])->validate()->execute();

    expect($ended->refresh())
        ->is_locked->toBeTrue()
        ->ended_at->toDateTimeString()->toBe('2026-12-01 16:00:00');
});

test('updating a work time without the locked flag keeps it running', function (): void {
    $workTime = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'name' => 'Development',
    ])->validate()->execute();

    $updated = UpdateWorkTime::make([
        'id' => $workTime->getKey(),
        'description' => 'Updated description',
    ])->validate()->execute();

    expect($updated)
        ->description->toBe('Updated description')
        ->is_locked->toBeFalse()
        ->ended_at->toBeNull();
});

test('an ended but unlocked pause does not refuse a new pause', function (): void {
    $workDay = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'is_daily_work_time' => true,
    ])->validate()->execute();

    app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'parent_id' => $workDay->getKey(),
        'started_at' => '2026-12-02 09:00:00',
        'ended_at' => '2026-12-02 09:30:00',
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => false,
    ]);

    $pause = CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'parent_id' => $workDay->getKey(),
        'is_daily_work_time' => true,
        'is_pause' => true,
    ])->validate()->execute();

    expect($pause->ended_at)->toBeNull()
        ->and($pause->is_pause)->toBeTrue();

    expect(fn () => CreateWorkTime::make([
        'user_id' => $this->user->getKey(),
        'parent_id' => $workDay->getKey(),
        'is_daily_work_time' => true,
        'is_pause' => true,
    ])->validate())->toThrow(ValidationException::class);
});
