<?php

use FluxErp\Livewire\Widgets\WorkedTimeToday;
use FluxErp\Models\User;
use FluxErp\Models\WorkTime;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

function wttWorkDay(int $userId, string $startedAt, ?string $endedAt = null): WorkTime
{
    return app(WorkTime::class)->create([
        'user_id' => $userId,
        'started_at' => $startedAt,
        'ended_at' => $endedAt,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => ! is_null($endedAt),
    ]);
}

function wttPause(WorkTime $workDay, string $startedAt, ?string $endedAt = null): WorkTime
{
    return app(WorkTime::class)->create([
        'user_id' => $workDay->user_id,
        'parent_id' => $workDay->getKey(),
        'started_at' => $startedAt,
        'ended_at' => $endedAt,
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => ! is_null($endedAt),
    ]);
}

test('renders successfully', function (): void {
    Livewire::test(WorkedTimeToday::class)
        ->assertOk();
});

test('refuses values sent from the browser', function (string $property, mixed $value): void {
    expect(fn () => Livewire::test(WorkedTimeToday::class)->set($property, $value))
        ->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    ['endedAt', '18:00'],
    ['isCounting', true],
    ['isPaused', true],
    ['loadedAt', 1],
    ['startedAt', '08:00'],
    ['workedMs', 3_600_000],
]);

test('shows nothing worked when not clocked in today', function (): void {
    $this->travelTo('2026-12-07 12:00:00');

    wttWorkDay($this->user->getKey(), '2026-12-06 08:00:00', '2026-12-06 16:00:00');

    Livewire::test(WorkedTimeToday::class)
        ->assertSet('workedMs', 0)
        ->assertSet('isCounting', false)
        ->assertSet('isPaused', false)
        ->assertSet('startedAt', null);
});

test('counts the running work day without pauses', function (): void {
    $this->travelTo('2026-12-07 12:00:00');

    $workDay = wttWorkDay($this->user->getKey(), '2026-12-07 08:00:00');
    wttPause($workDay, '2026-12-07 10:00:00', '2026-12-07 10:30:00');

    Livewire::test(WorkedTimeToday::class)
        ->assertSet('workedMs', (3 * 60 + 30) * 60000)
        ->assertSet('isCounting', true)
        ->assertSet('isPaused', false)
        ->assertSet('startedAt', '8:00 AM');
});

test('stands still during a running pause', function (): void {
    $this->travelTo('2026-12-07 12:00:00');

    $workDay = wttWorkDay($this->user->getKey(), '2026-12-07 08:00:00');
    wttPause($workDay, '2026-12-07 11:00:00');

    Livewire::test(WorkedTimeToday::class)
        ->assertSet('workedMs', 3 * 60 * 60000)
        ->assertSet('isCounting', false)
        ->assertSet('isPaused', true);
});

test('adds finished work days of today and ignores other users', function (): void {
    $this->travelTo('2026-12-07 15:00:00');

    $finished = wttWorkDay($this->user->getKey(), '2026-12-07 07:00:00', '2026-12-07 11:00:00');
    wttPause($finished, '2026-12-07 09:00:00', '2026-12-07 09:15:00');
    wttWorkDay($this->user->getKey(), '2026-12-07 14:00:00');

    wttWorkDay(User::factory()->create()->getKey(), '2026-12-07 06:00:00');

    Livewire::test(WorkedTimeToday::class)
        ->assertSet('workedMs', (4 * 60 + 45) * 60000)
        ->assertSet('isCounting', true)
        ->assertSet('startedAt', '7:00 AM')
        ->assertSet('endedAt', null);
});

test('counts a shift running since yesterday in full', function (): void {
    $this->travelTo('2026-12-07 02:00:00');

    wttWorkDay($this->user->getKey(), '2026-12-06 22:00:00');

    Livewire::test(WorkedTimeToday::class)
        ->assertSet('workedMs', 4 * 60 * 60000)
        ->assertSet('isCounting', true);
});

test('keeps a finished night shift that ended today', function (): void {
    $this->travelTo('2026-12-07 09:00:00');

    wttWorkDay($this->user->getKey(), '2026-12-06 22:00:00', '2026-12-07 06:00:00');

    Livewire::test(WorkedTimeToday::class)
        ->assertSet('workedMs', 8 * 60 * 60000)
        ->assertSet('isCounting', false)
        ->assertSet('startedAt', '10:00 PM')
        ->assertSet('endedAt', '6:00 AM');
});

test('starts today at midnight in the timezone of the user', function (): void {
    $this->user->update(['timezone' => 'Europe/Berlin']);
    $this->travelTo('2026-12-07 10:00:00');

    wttWorkDay($this->user->getKey(), '2026-12-06 22:00:00', '2026-12-06 22:50:00');
    wttWorkDay($this->user->getKey(), '2026-12-06 23:10:00', '2026-12-06 23:30:00');

    Livewire::test(WorkedTimeToday::class)
        ->assertSet('workedMs', 20 * 60000)
        ->assertSet('startedAt', '12:10 AM');
});

test('reloads when the work day changes', function (): void {
    $this->travelTo('2026-12-07 12:00:00');

    $workDay = wttWorkDay($this->user->getKey(), '2026-12-07 08:00:00');

    $component = Livewire::test(WorkedTimeToday::class)
        ->assertSet('isCounting', true)
        ->assertSet('isPaused', false);

    wttPause($workDay, '2026-12-07 12:00:00');
    $this->travel(10)->minutes();

    $component->call('loadData')
        ->assertSet('workedMs', 4 * 60 * 60000)
        ->assertSet('isCounting', false)
        ->assertSet('isPaused', true);
});

test('ignores a work day that is booked to end later today', function (): void {
    $this->travelTo('2026-12-07 12:00:00');

    wttWorkDay($this->user->getKey(), '2026-12-07 08:00:00', '2026-12-07 10:00:00');
    wttWorkDay($this->user->getKey(), '2026-12-07 13:00:00', '2026-12-07 17:00:00');

    Livewire::test(WorkedTimeToday::class)
        ->assertSet('workedMs', 2 * 60 * 60000)
        ->assertSet('endedAt', '10:00 AM');
});

test('listens on a channel the work day of the user is broadcast to', function (): void {
    $workDay = wttWorkDay($this->user->getKey(), now()->toDateTimeString());

    $component = Livewire::test(WorkedTimeToday::class);
    $subscription = collect(data_get($component->effects, 'xjs', []))
        ->pluck('expression')
        ->first(fn (string $expression): bool => str_starts_with($expression, 'window.fluxWidgetLiveUpdates('));
    $listeners = json_decode(Str::beforeLast(Str::after($subscription, '$wire, '), ')'), true)['listeners'];

    $broadcastChannels = collect($workDay->broadcastOn('dailyUpdated'))
        ->map(fn ($channel): string => Str::after($channel->name, 'private-'));

    expect($listeners)->toContain([$this->user->getMorphClass() . '.' . $this->user->getKey(), '.WorkTimeDailyUpdated'])
        ->and($broadcastChannels)->toContain($this->user->getMorphClass() . '.' . $this->user->getKey());
});

test('does not count an ended but unlocked work day as running', function (): void {
    $this->travelTo('2026-12-07 12:00:00');

    app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'started_at' => '2026-12-06 08:00:00',
        'ended_at' => '2026-12-06 16:00:00',
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
    ]);

    Livewire::test(WorkedTimeToday::class)
        ->assertSet('workedMs', 0)
        ->assertSet('isCounting', false)
        ->assertSet('startedAt', null);
});

test('shows the end of an unlocked work day that ended today', function (): void {
    $this->travelTo('2026-12-07 12:00:00');

    app(WorkTime::class)->create([
        'user_id' => $this->user->getKey(),
        'started_at' => '2026-12-07 08:00:00',
        'ended_at' => '2026-12-07 10:00:00',
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => false,
    ]);

    Livewire::test(WorkedTimeToday::class)
        ->assertSet('workedMs', 2 * 60 * 60000)
        ->assertSet('isCounting', false)
        ->assertSet('endedAt', '10:00 AM');
});
