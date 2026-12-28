<?php

use Carbon\Carbon;
use FluxErp\Enums\DepreciationMethodEnum;
use FluxErp\Support\Calculation\DepreciationScheduleGenerator;

function generateYearlyRoundedDepreciations(
    string|int $acquisitionCost,
    int $usefulLifeMonths,
    string $startsAt,
    string|int|null $openingBookValue = null,
    ?string $externallyDepreciatedUntil = null,
    string|int $residualValue = 0,
): array {
    return new DepreciationScheduleGenerator()->generate(
        $acquisitionCost,
        $residualValue,
        $usefulLifeMonths,
        DepreciationMethodEnum::Linear,
        Carbon::parse($startsAt),
        $openingBookValue,
        $externallyDepreciatedUntil ? Carbon::parse($externallyDepreciatedUntil) : null,
        true,
    );
}

function depreciationAmountsOfYear(array $schedule, int $year): array
{
    return array_column(
        array_filter(
            $schedule,
            fn (array $depreciation): bool => str_starts_with($depreciation['booking_date'], (string) $year)
        ),
        'amount'
    );
}

test('the first year absorbs the cents of the acquisition cost', function (): void {
    // 20.00 % of 3701.75 for 8 months = 493.57, rounded to 494 plus 0.75
    $schedule = generateYearlyRoundedDepreciations('3701.75', 60, '2024-05-10');

    expect(depreciationAmountsOfYear($schedule, 2024))
        ->toBe(['61.66', '61.67', '61.66', '61.67', '61.67', '61.66', '61.67', '63.09'])
        ->and($schedule[7]['book_value_after'])->toBe('3207.00');
});

test('a full year depreciates a whole amount with the cents spread over the months', function (): void {
    // 14.29 % of 3100 = 442.99
    $schedule = generateYearlyRoundedDepreciations(3100, 84, '2023-06-10');

    expect(depreciationAmountsOfYear($schedule, 2024))->toBe([
        '36.91', '36.92', '36.91', '36.92', '36.92', '36.91',
        '36.92', '36.92', '36.91', '36.92', '36.92', '36.92',
    ])
        ->and($schedule[6]['book_value_after'])->toBe('2842.00')
        ->and($schedule[18]['book_value_after'])->toBe('2399.00');
});

test('the yearly amount is rounded to the nearest whole amount', function (): void {
    // 20.00 % of 3701 = 740.20
    $schedule = generateYearlyRoundedDepreciations(3701, 60, '2024-05-10');

    expect(array_reduce(
        depreciationAmountsOfYear($schedule, 2025),
        fn (string $carry, string $amount): string => bcadd($carry, $amount, 2),
        '0'
    ))->toBe('740.00');
});

test('the yearly amount follows the depreciation rate with two decimals', function (): void {
    // 16.67 % of 36000 = 6001.20
    $schedule = generateYearlyRoundedDepreciations(36000, 72, '2025-01-01');

    expect($schedule[11]['book_value_after'])->toBe('29999.00');
});

test('a memo value does not lower the yearly amount but a residual value does', function (): void {
    // 33.33 % of 1001 = 333.63, of 1000 = 333.30
    expect(generateYearlyRoundedDepreciations(1001, 36, '2025-01-01', residualValue: 1)[11]['book_value_after'])
        ->toBe('667.00')
        ->and(generateYearlyRoundedDepreciations(1003, 36, '2025-01-01', residualValue: 3)[11]['book_value_after'])
        ->toBe('670.00');
});

test('the last month absorbs the rounding and the plan never falls below the residual value', function (): void {
    $schedule = generateYearlyRoundedDepreciations(3701, 60, '2024-05-10');

    expect($schedule)->toHaveCount(60)
        ->and(depreciationAmountsOfYear($schedule, 2029))->toBe(['61.66', '61.67', '61.66', '63.01'])
        ->and(array_last($schedule)['book_value_after'])->toBe('0.00');

    $schedule = generateYearlyRoundedDepreciations(3701, 60, '2024-05-10', residualValue: 1);

    expect(array_last($schedule)['book_value_after'])->toBe('1.00');
});

test('the plan continues the yearly amount from the opening book value', function (): void {
    $schedule = generateYearlyRoundedDepreciations(3100, 84, '2023-06-10', 1955, '2025-12-31');

    expect($schedule)->toHaveCount(53)
        ->and($schedule[0])->toMatchArray(['booking_date' => '2026-01-31', 'amount' => '36.91'])
        ->and($schedule[11]['book_value_after'])->toBe('1512.00')
        ->and(array_last($schedule))->toMatchArray([
            'booking_date' => '2030-05-31',
            'book_value_after' => '0.00',
        ]);
});

test('the rounding of earlier years does not push the opening book value off the plan', function (): void {
    // 7.69 % of 580 = 44.60, so eight years depreciated 8 * 45 = 360
    $schedule = generateYearlyRoundedDepreciations(580, 156, '2018-01-01', 220, '2025-12-31', 1);

    expect($schedule[11]['book_value_after'])->toBe('175.00')
        ->and(array_last($schedule)['book_value_after'])->toBe('1.00');
});

test('an opening book value off the plan is spread before the yearly amount is rounded', function (): void {
    $schedule = generateYearlyRoundedDepreciations(6000, 36, '2025-01-01', 2500, '2025-12-31');

    expect($schedule)->toHaveCount(24)
        ->and($schedule[11]['book_value_after'])->toBe('1250.00')
        ->and(array_last($schedule))->toMatchArray(['amount' => '104.17', 'book_value_after' => '0.00']);
});

test('no month is negative and the plan always adds up', function (): void {
    foreach ([[10, 60], [100, 84], ['999.99', 7], ['2499.50', 13], [36000, 72], ['155.55', 120]] as [$cost, $months]) {
        foreach (range(1, 12) as $month) {
            $schedule = generateYearlyRoundedDepreciations($cost, $months, '2025-' . $month . '-01');
            $sum = array_reduce(
                $schedule,
                fn (string $carry, array $row): string => bcadd($carry, $row['amount'], 2),
                '0'
            );

            expect($sum)->toBe(bcadd((string) $cost, '0', 2))
                ->and(count($schedule))->toBeLessThanOrEqual($months)
                ->and(min(array_map(floatval(...), array_column($schedule, 'amount'))))->toBeGreaterThan(0);
        }
    }
});

test('months without an amount do not shift the dates of the following ones', function (): void {
    // 20.00 % of 20 for one month rounds to nothing
    $schedule = generateYearlyRoundedDepreciations(20, 60, '2025-12-01');

    expect($schedule[0])->toMatchArray([
        'booking_date' => '2026-01-31',
        'amount' => '0.33',
        'book_value_after' => '19.67',
    ]);
});

test('an opening book value without its date or below the residual value is rejected', function (
    ?string $externallyDepreciatedUntil,
    string $message
): void {
    expect(fn () => generateYearlyRoundedDepreciations(
        3100,
        84,
        '2023-06-10',
        99,
        $externallyDepreciatedUntil,
        100
    ))
        ->toThrow(InvalidArgumentException::class, $message);
})
    ->with([
        'without the date' => [null, 'requires the date'],
        'below the residual value' => ['2025-12-31', 'cannot be lower than the residual value'],
    ]);

test('a yearly amount that rounds to nothing is rejected', function (): void {
    generateYearlyRoundedDepreciations(4, 120, '2025-01-01');
})->throws(InvalidArgumentException::class);
