<?php

use FluxErp\Models\Activity;
use FluxErp\Models\User;
use FluxErp\Models\WorkTime;

beforeEach(function (): void {
    $this->workTime = app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'started_at' => '2026-12-10 07:02:40',
        'is_daily_work_time' => true,
        'is_locked' => false,
    ]);
    $this->workTime->update(['ended_at' => '2026-12-10 15:31:10', 'is_locked' => true]);
});

test('clocking out is a recording and not a correction', function (): void {
    $history = $this->workTime->timeHistory();

    expect($history['started_at']->toDateTimeString())->toBe('2026-12-10 07:02:40')
        ->and($history['ended_at']->toDateTimeString())->toBe('2026-12-10 15:31:10')
        ->and($history['corrections'])->toBeEmpty();
});

test('several corrections keep the first recorded time and their order', function (): void {
    $this->workTime->update(['ended_at' => '2026-12-10 16:00:00']);
    $this->workTime->update(['ended_at' => null, 'is_locked' => false]);
    $this->workTime->update(['ended_at' => '2026-12-10 16:30:00', 'is_locked' => true]);

    $history = $this->workTime->timeHistory();

    expect($history['ended_at']->toDateTimeString())->toBe('2026-12-10 15:31:10')
        ->and(array_map(
            fn (array $correction): array => [
                $correction['changes']['ended_at']['old']?->format('H:i'),
                $correction['changes']['ended_at']['new']?->format('H:i'),
            ],
            $history['corrections']
        ))->toBe([['15:31', '16:00'], ['16:00', null], [null, '16:30']])
        ->and($history['corrections'][0]['causer']->is($this->user))->toBeTrue();
});

test('losing the seconds in the edit form is not a correction', function (): void {
    $this->workTime->update([
        'started_at' => '2026-12-10 07:02:00',
        'ended_at' => '2026-12-10 15:31:00',
        'description' => 'Note',
    ]);

    expect($this->workTime->timeHistory()['corrections'])->toBeEmpty();
});

test('a changed break is a correction', function (): void {
    $this->workTime->update(['paused_time_ms' => 1800000]);

    expect($this->workTime->timeHistory()['corrections'][0]['changes'])
        ->toBe(['paused_time_ms' => ['old' => 0, 'new' => 1800000]]);
});

test('reads entries that keep their values in properties', function (): void {
    $manager = User::factory()->create();
    $this->workTime->activitiesAsSubject()->delete();

    foreach ([
        ['created', ['attributes' => ['started_at' => '2026-12-10T07:02:40.000000Z', 'ended_at' => null]]],
        ['updated', [
            'old' => ['started_at' => '2026-12-10T07:02:40.000000Z'],
            'attributes' => ['started_at' => '2026-12-10T07:15:00.000000Z'],
        ]],
    ] as [$event, $properties]) {
        app(Activity::class)->forceFill([
            'log_name' => 'model_events',
            'description' => $event,
            'event' => $event,
            'subject_type' => $this->workTime->getMorphClass(),
            'subject_id' => $this->workTime->getKey(),
            'causer_type' => $manager->getMorphClass(),
            'causer_id' => $manager->getKey(),
            'properties' => json_encode($properties),
        ])->save();
    }

    $history = $this->workTime->unsetRelations()->timeHistory();

    expect($history['started_at']->toDateTimeString())->toBe('2026-12-10 07:02:40')
        ->and($history['corrections'])->toHaveCount(1)
        ->and($history['corrections'][0]['causer']->is($manager))->toBeTrue();
});

test('the recorded end is unknown once its entry is pruned', function (): void {
    $this->workTime->activitiesAsSubject()->where('event', 'updated')->delete();
    $this->workTime->update(['ended_at' => '2026-12-10 16:00:00']);

    $history = $this->workTime->unsetRelations()->timeHistory();

    expect($history['started_at'])->not->toBeNull()
        ->and($history['ended_at'])->toBeNull()
        ->and($history['corrections'])->toHaveCount(1);
});
