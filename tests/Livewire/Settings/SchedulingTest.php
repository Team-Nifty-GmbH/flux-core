<?php

use FluxErp\Livewire\Settings\Scheduling;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Scheduling::class)
        ->assertOk();
});

test('edit with null resets form and opens modal', function (): void {
    Livewire::test(Scheduling::class)
        ->call('edit')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('schedule.id', null)
        ->assertSet('schedule.name', null)
        ->assertSet('schedule.is_active', true);
});

test('renders parameters that do not fit the inputs of the other repeat methods', function (string $method, array $parameters): void {
    Livewire::test(Scheduling::class)
        ->set('schedule.cron.methods.basic', $method)
        ->set('schedule.cron.parameters.basic', $parameters)
        ->assertOk()
        ->assertSet('schedule.cron.parameters.basic', $parameters);
})->with([
    'a day of month above the highest hour' => ['monthlyOn', [31, '15:00', null]],
    'an hour where another method keeps a time' => ['twiceDaily', [1, 13, null]],
]);

test('switching the repeat method clears the parameters of the previous one', function (): void {
    Livewire::test(Scheduling::class)
        ->set('schedule.cron.methods.basic', 'monthlyOn')
        ->set('schedule.cron.parameters.basic', [28, '15:00', null])
        ->set('schedule.cron.methods.basic', 'twiceDaily')
        ->assertOk()
        ->assertSet('schedule.cron.parameters.basic', [null, null, null]);
});

test('renders the time picker without a schedule preview', function (): void {
    $html = Livewire::test(Scheduling::class)
        ->set('schedule.cron.methods.basic', 'dailyAt')
        ->html();

    expect($html)
        ->toContain('tallstackui_formTime(')
        ->not->toContain('<x-')
        ->not->toContain('previewSchedule');
});

test('previews the next runs of a schedule with timezone in app timezone', function (): void {
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 3, 27, 12, 0, 0, 'UTC'));

    $component = Livewire::test(Scheduling::class)
        ->set('schedule.cron.methods.basic', 'dailyAt')
        ->set('schedule.cron.parameters.basic', ['06:00', null, null])
        ->set('schedule.timezone', 'Europe/Berlin');

    $dates = array_column($component->instance()->schedule->getNextExecutionDates(3), 'date');

    expect($dates)->toBe(['2026-03-28 05:00:00', '2026-03-29 04:00:00', '2026-03-30 04:00:00']);
});

test('previews the next runs of a schedule without timezone in app timezone', function (): void {
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 3, 27, 12, 0, 0, 'UTC'));

    $component = Livewire::test(Scheduling::class)
        ->set('schedule.cron.methods.basic', 'dailyAt')
        ->set('schedule.cron.parameters.basic', ['06:00', null, null]);

    $dates = array_column($component->instance()->schedule->getNextExecutionDates(2), 'date');

    expect($dates)->toBe(['2026-03-28 06:00:00', '2026-03-29 06:00:00']);
});

test('previews only runs on the chosen days inside the between window', function (): void {
    // Friday 16:00, hourly at :30 on weekdays between 08:00 and 17:00.
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 12, 18, 16, 0, 0, 'UTC'));

    $component = Livewire::test(Scheduling::class)
        ->set('schedule.cron.methods.basic', 'hourlyAt')
        ->set('schedule.cron.parameters.basic', [30, null, null])
        ->set('schedule.cron.methods.dayConstraint', 'weekdays')
        ->set('schedule.cron.methods.timeConstraint', 'between')
        ->set('schedule.cron.parameters.timeConstraint', ['08:00', '17:00']);

    $dates = array_column($component->instance()->schedule->getNextExecutionDates(3), 'date');

    expect($dates)->toBe(['2026-12-18 16:30:00', '2026-12-21 08:30:00', '2026-12-21 09:30:00']);
});

test('previews the runs after a future due_at inside the between window', function (): void {
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 12, 18, 10, 0, 0, 'UTC'));

    $component = Livewire::test(Scheduling::class)
        ->set('schedule.cron.methods.basic', 'hourlyAt')
        ->set('schedule.cron.parameters.basic', [30, null, null])
        ->set('schedule.cron.methods.dayConstraint', 'weekdays')
        ->set('schedule.cron.methods.timeConstraint', 'between')
        ->set('schedule.cron.parameters.timeConstraint', ['08:00', '17:00'])
        ->set('schedule.due_at', '2026-12-18 16:30:00');

    // The due_at itself comes first, followed by the requested number of runs after it.
    $dates = array_column($component->instance()->schedule->getNextExecutionDates(2), 'date');

    expect($dates)->toBe(['2026-12-18 16:30:00', '2026-12-21 08:30:00', '2026-12-21 09:30:00']);
});

test('a new schedule starts with the display timezone', function (): void {
    config()->set('flux.display_timezone', 'Europe/Berlin');

    Livewire::test(Scheduling::class)
        ->call('edit')
        ->assertSet('schedule.timezone', 'Europe/Berlin');
});

test('editing a schedule without timezone keeps it without timezone', function (): void {
    config()->set('flux.display_timezone', 'Europe/Berlin');

    $schedule = FluxErp\Models\Schedule::query()->create([
        'name' => 'ProcessSubscriptionOrder',
        'class' => FluxErp\Invokable\ProcessSubscriptionOrder::class,
        'type' => 'invokable',
        'cron' => [
            'methods' => ['basic' => 'dailyAt', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => ['06:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'parameters' => ['orderId' => 1],
        'is_active' => true,
    ]);

    Livewire::test(Scheduling::class)
        ->call('edit', $schedule->getKey())
        ->assertSet('schedule.id', $schedule->getKey())
        ->assertSet('schedule.timezone', null);
});
