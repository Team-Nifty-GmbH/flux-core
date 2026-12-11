<?php

use FluxErp\Actions\Schedule\CreateSchedule;
use FluxErp\Actions\Schedule\UpdateSchedule;
use FluxErp\Invokable\ProcessSubscriptionOrder;
use FluxErp\Models\Schedule;
use Illuminate\Support\Facades\DB;

test('create schedule requires name and cron', function (): void {
    CreateSchedule::assertValidationErrors([], ['name', 'cron']);
});

test('a schedule with an unknown repeatable name can still be updated', function (): void {
    $schedule = Schedule::query()->create([
        'name' => 'Miete Buero Salzstrasse (Auftrag 941)',
        'class' => ProcessSubscriptionOrder::class,
        'type' => 'invokable',
        'cron' => [
            'methods' => ['basic' => 'monthlyOn', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => [1, '06:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'parameters' => ['orderId' => 1],
        'is_active' => true,
    ]);

    $updated = UpdateSchedule::make([
        'id' => $schedule->getKey(),
        'parameters' => ['orderId' => 2],
    ])
        ->validate()
        ->execute();

    expect(data_get($updated->parameters, 'orderId'))->toBe(2);
});

test('updating a schedule cannot clear its repetition', function (): void {
    $schedule = Schedule::query()->create([
        'name' => 'ProcessSubscriptionOrder',
        'class' => ProcessSubscriptionOrder::class,
        'type' => 'invokable',
        'cron' => [
            'methods' => ['basic' => 'yearlyOn', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => [4, 1, '06:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'parameters' => ['orderId' => 1],
        'is_active' => true,
    ]);

    UpdateSchedule::assertValidationErrors(
        [
            'id' => $schedule->getKey(),
            'cron' => [
                'methods' => ['basic' => null, 'dayConstraint' => null, 'timeConstraint' => null],
                'parameters' => ['basic' => [], 'dayConstraint' => [], 'timeConstraint' => []],
            ],
        ],
        ['cron.methods.basic']
    );

    expect(data_get($schedule->refresh()->cron, 'methods.basic'))->toBe('yearlyOn');
});

test('a schedule only accepts a valid timezone', function (): void {
    $schedule = Schedule::query()->create([
        'name' => 'ProcessSubscriptionOrder',
        'class' => ProcessSubscriptionOrder::class,
        'type' => 'invokable',
        'cron' => [
            'methods' => ['basic' => 'dailyAt', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => ['06:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'parameters' => ['orderId' => 1],
        'is_active' => true,
    ]);

    UpdateSchedule::assertValidationErrors(
        ['id' => $schedule->getKey(), 'timezone' => 'Europe/Nowhere'],
        ['timezone']
    );

    expect($schedule->refresh()->timezone)->toBeNull();

    $updated = UpdateSchedule::make(['id' => $schedule->getKey(), 'timezone' => 'Europe/Berlin'])
        ->validate()
        ->execute();

    expect($updated->timezone)->toBe('Europe/Berlin');
});

test('create schedule rejects an invalid timezone', function (): void {
    CreateSchedule::assertValidationErrors(['timezone' => 'Mars/Olympus'], ['timezone']);
});

test('a new schedule knows its cron expression before its first run', function (): void {
    $schedule = Schedule::query()->create([
        'name' => 'ProcessSubscriptionOrder',
        'class' => ProcessSubscriptionOrder::class,
        'type' => 'invokable',
        'cron' => [
            'methods' => ['basic' => 'monthlyOn', 'dayConstraint' => 'weekdays', 'timeConstraint' => null],
            'parameters' => ['basic' => [1, '06:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'parameters' => ['orderId' => 1],
        'is_active' => true,
    ]);

    expect($schedule->refresh()->cron_expression)->toBe('0 6 1 * 1-5');
});

test('changing the rhythm of a schedule changes its cron expression', function (): void {
    $schedule = Schedule::query()->create([
        'name' => 'ProcessSubscriptionOrder',
        'class' => ProcessSubscriptionOrder::class,
        'type' => 'invokable',
        'cron' => [
            'methods' => ['basic' => 'monthlyOn', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => [1, '06:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'parameters' => ['orderId' => 1],
        'is_active' => true,
    ]);

    UpdateSchedule::make([
        'id' => $schedule->getKey(),
        'cron' => [
            'methods' => ['basic' => 'yearlyOn', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => [4, 1, '07:30'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
    ])
        ->validate()
        ->execute();

    expect($schedule->refresh()->cron_expression)->toBe('30 7 1 4 *');
});

test('the migration fills the cron expression of schedules that never ran', function (): void {
    $schedule = Schedule::query()->create([
        'name' => 'ProcessSubscriptionOrder',
        'class' => ProcessSubscriptionOrder::class,
        'type' => 'invokable',
        'cron' => [
            'methods' => ['basic' => 'monthlyOn', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => [28, '06:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'parameters' => ['orderId' => 1],
        'is_active' => true,
    ]);
    DB::table('schedules')->where('id', $schedule->getKey())->update(['cron_expression' => null]);

    (require __DIR__ . '/../../../../database/migrations/2026_12_09_000001_fill_cron_expression_in_schedules_table.php')->up();

    expect($schedule->refresh()->cron_expression)->toBe('0 6 28 * *');
});
