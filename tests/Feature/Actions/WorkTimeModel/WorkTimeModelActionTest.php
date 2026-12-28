<?php

use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Actions\WorkTimeModel\DeleteWorkTimeModel;
use FluxErp\Actions\WorkTimeModel\UpdateWorkTimeModel;

test('create work time model', function (): void {
    $model = CreateWorkTimeModel::make([
        'name' => '40h Week',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
    ])->validate()->execute();

    expect($model)->name->toBe('40h Week');
});

test('create work time model requires name and hours', function (): void {
    CreateWorkTimeModel::assertValidationErrors([], ['name', 'weekly_hours']);
});

test('update work time model', function (): void {
    $model = CreateWorkTimeModel::make([
        'name' => '40h Week',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
    ])->validate()->execute();

    $updated = UpdateWorkTimeModel::make([
        'id' => $model->getKey(),
        'name' => '35h Week',
        'weekly_hours' => 35,
    ])->validate()->execute();

    expect($updated)->name->toBe('35h Week');
});

test('update work time model stores an empty break as zero', function (): void {
    $model = CreateWorkTimeModel::make([
        'name' => '40h Week',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
    ])->validate()->execute();

    $updated = UpdateWorkTimeModel::make([
        'id' => $model->getKey(),
        'schedules' => [
            [
                'week_number' => 1,
                'days' => [
                    [
                        'weekday' => 1,
                        'start_time' => '08:00',
                        'end_time' => '16:00',
                        'work_hours' => 8,
                        'break_minutes' => null,
                    ],
                ],
            ],
        ],
    ])->validate()->execute();

    expect($updated->schedules)->toHaveCount(1)
        ->and($updated->schedules->first()->break_minutes)->toBe(0);
});

test('delete work time model', function (): void {
    $model = CreateWorkTimeModel::make([
        'name' => 'Temp',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'none',
    ])->validate()->execute();

    expect(DeleteWorkTimeModel::make(['id' => $model->getKey()])
        ->validate()->execute())->toBeTrue();
});

test('update work time model stores break rules', function (): void {
    $model = CreateWorkTimeModel::make([
        'name' => '40h Week',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
    ])->validate()->execute();

    $updated = UpdateWorkTimeModel::make([
        'id' => $model->getKey(),
        'break_rules' => [
            ['after_hours' => 6, 'value' => 30, 'is_percentage' => false],
        ],
    ])->validate()->execute();

    expect($updated->fresh()->break_rules)->toEqual([
        ['after_hours' => 6, 'value' => 30, 'is_percentage' => false],
    ]);
});

test('break rules need a threshold and a value', function (): void {
    $model = CreateWorkTimeModel::make([
        'name' => '40h Week',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
    ])->validate()->execute();

    UpdateWorkTimeModel::assertValidationErrors(
        [
            'id' => $model->getKey(),
            'break_rules' => [['is_percentage' => true]],
        ],
        ['break_rules.0.after_hours', 'break_rules.0.value']
    );

    expect($model->fresh()->break_rules)->toBeNull();
});

test('break rules reject invalid values', function (array $breakRules, array $errors): void {
    $data = [
        'name' => '40h Week',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'break_rules' => $breakRules,
    ];

    CreateWorkTimeModel::assertValidationErrors($data, $errors);

    $model = CreateWorkTimeModel::make(array_merge($data, ['break_rules' => null]))->validate()->execute();

    UpdateWorkTimeModel::assertValidationErrors(
        ['id' => $model->getKey(), 'break_rules' => $breakRules],
        $errors
    );
})->with([
    'percentage of 100' => [
        [['after_hours' => 10, 'value' => 100, 'is_percentage' => true]],
        ['break_rules.0.value'],
    ],
    'percentage above 100' => [
        [['after_hours' => 6, 'value' => 150, 'is_percentage' => true]],
        ['break_rules.0.value'],
    ],
    'negative minutes' => [
        [['after_hours' => 6, 'value' => -30, 'is_percentage' => false]],
        ['break_rules.0.value'],
    ],
    'negative threshold' => [
        [['after_hours' => -1, 'value' => 30, 'is_percentage' => false]],
        ['break_rules.0.after_hours'],
    ],
    'same threshold twice' => [
        [
            ['after_hours' => 6, 'value' => 30, 'is_percentage' => false],
            ['after_hours' => 6, 'value' => 45, 'is_percentage' => false],
        ],
        ['break_rules.0.after_hours', 'break_rules.1.after_hours'],
    ],
]);

test('a percentage break below 100 is accepted', function (): void {
    $model = CreateWorkTimeModel::make([
        'name' => '40h Week',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'break_rules' => [['after_hours' => 4, 'value' => 10, 'is_percentage' => true]],
    ])->validate()->execute();

    expect($model->break_rules)->toEqual([['after_hours' => 4, 'value' => 10, 'is_percentage' => true]]);
});
