<?php

use FluxErp\Actions\FixedAsset\BookFixedAssetDepreciations;
use FluxErp\Actions\FixedAsset\CreateFixedAsset;
use FluxErp\Actions\FixedAsset\DisposeFixedAsset;
use FluxErp\Actions\FixedAsset\RevertFixedAssetDisposal;
use FluxErp\Actions\FixedAsset\UpdateFixedAsset;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Models\FixedAsset;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\LedgerBooking;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->travelTo('2026-12-15');

    $account = fn (LedgerAccountTypeEnum $type): int => LedgerAccount::factory()
        ->create(['tenant_id' => $this->dbTenant->getKey(), 'ledger_account_type_enum' => $type])
        ->getKey();

    $this->assetAccountId = $account(LedgerAccountTypeEnum::Asset);
    $this->depreciationAccountId = $account(LedgerAccountTypeEnum::Expense);
    $this->disposalAccountId = $account(LedgerAccountTypeEnum::Expense);
});

function createTakenOverFixedAsset(array $overrides = []): FixedAsset
{
    return CreateFixedAsset::make(array_merge([
        'ledger_account_id' => test()->assetAccountId,
        'depreciation_ledger_account_id' => test()->depreciationAccountId,
        'name' => 'Delivery van',
        'acquired_at' => '2026-03-20',
        'externally_depreciated_until' => '2026-05-31',
        'acquisition_cost' => 36000,
        'opening_book_value' => '34400.50',
        'useful_life_months' => 72,
    ], $overrides))
        ->validate()
        ->execute();
}

function updateTakenOverFixedAsset(FixedAsset $fixedAsset, array $data): FixedAsset
{
    return UpdateFixedAsset::make(array_merge(['id' => $fixedAsset->getKey()], $data))
        ->validate()
        ->execute();
}

function bookTakenOverFixedAsset(FixedAsset $fixedAsset, string $until): int
{
    return BookFixedAssetDepreciations::make([
        'fixed_asset_id' => $fixedAsset->getKey(),
        'until' => $until,
    ])
        ->validate()
        ->execute();
}

test('the plan continues the original monthly amount and the last month absorbs the difference', function (): void {
    $fixedAsset = createTakenOverFixedAsset();
    $depreciations = $fixedAsset->depreciations()->orderBy('sequence')->get();

    expect($fixedAsset->opening_book_value)->toEqual(34400.5)
        ->and($fixedAsset->book_value)->toEqual(34400.5)
        ->and($depreciations)->toHaveCount(69)
        ->and($depreciations->first()->booking_date->toDateString())->toBe('2026-06-30')
        ->and($depreciations->first()->amount)->toEqual(500)
        ->and($depreciations->first()->book_value_after)->toEqual(33900.5)
        ->and($depreciations->last()->booking_date->toDateString())->toBe('2032-02-29')
        ->and($depreciations->last()->amount)->toEqual(400.5)
        ->and($depreciations->last()->book_value_after)->toEqual(0)
        ->and($fixedAsset->depreciations()->sum('amount'))->toEqual(34400.5);
});

test('an opening book value off the plan is spread over the remaining months', function (
    int $openingBookValue,
    float $first,
    float $last
): void {
    $fixedAsset = createTakenOverFixedAsset([
        'acquired_at' => '2025-01-10',
        'externally_depreciated_until' => '2025-12-31',
        'acquisition_cost' => 6000,
        'opening_book_value' => $openingBookValue,
        'useful_life_months' => 36,
    ]);
    $depreciations = $fixedAsset->depreciations()->orderBy('sequence')->get();

    expect($depreciations)->toHaveCount(24)
        ->and($depreciations->first()->booking_date->toDateString())->toBe('2026-01-31')
        ->and($depreciations->first()->amount)->toEqual($first)
        ->and($depreciations->last()->booking_date->toDateString())->toBe('2027-12-31')
        ->and($depreciations->last()->amount)->toEqual($last)
        ->and($depreciations->last()->book_value_after)->toEqual(0);
})
    ->with([
        'fits' => [4000, 166.67, 166.59],
        'one monthly amount below' => [3834, 166.67, 0.59],
        'far below' => [2500, 104.16, 104.32],
        'far above' => [5500, 229.16, 229.32],
    ]);

test('the opening book value is depreciated down to the residual value', function (): void {
    $fixedAsset = createTakenOverFixedAsset(['residual_value' => 1]);

    expect($fixedAsset->depreciations()->sum('amount'))->toEqual(34399.5)
        ->and($fixedAsset->depreciations()->orderByDesc('sequence')->first()->book_value_after)->toEqual(1);
});

test('an opening book value without anything left to depreciate has no plan', function (array $overrides): void {
    $fixedAsset = createTakenOverFixedAsset($overrides);

    expect($fixedAsset->depreciations()->count())->toBe(0)
        ->and($fixedAsset->book_value)->toEqual(data_get($overrides, 'opening_book_value'));
})
    ->with([
        'fully depreciated' => [['opening_book_value' => 0]],
        'residual value after the useful life' => [[
            'opening_book_value' => 1,
            'residual_value' => 1,
            'useful_life_months' => 2,
        ]],
    ]);

test('the opening book value may equal the acquisition cost', function (): void {
    $fixedAsset = createTakenOverFixedAsset(['opening_book_value' => 36000]);

    expect($fixedAsset->book_value)->toEqual(36000)
        ->and($fixedAsset->depreciations()->count())->toBe(69)
        ->and($fixedAsset->depreciations()->orderBy('sequence')->first()->amount)->toEqual(521.73)
        ->and($fixedAsset->depreciations()->orderByDesc('sequence')->first()->amount)->toEqual(522.36);
});

test('an invalid opening book value is rejected', function (array $overrides, string $attribute): void {
    try {
        createTakenOverFixedAsset($overrides);
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe([$attribute])
            ->and(FixedAsset::query()->count())->toBe(0);

        return;
    }

    $this->fail('The opening book value has been accepted.');
})
    ->with([
        'without the date' => [['externally_depreciated_until' => null], 'opening_book_value'],
        'negative' => [['opening_book_value' => -1], 'opening_book_value'],
        'more than two decimals' => [['opening_book_value' => '1000.009'], 'opening_book_value'],
        'above the acquisition cost' => [['opening_book_value' => '36000.01'], 'opening_book_value'],
        'below the residual value' => [
            ['opening_book_value' => 99, 'residual_value' => 100],
            'opening_book_value',
        ],
        'no months left' => [['useful_life_months' => 3], 'useful_life_months'],
    ]);

test('booking reduces the opening book value and starts after the months depreciated elsewhere', function (): void {
    $fixedAsset = createTakenOverFixedAsset();

    expect(bookTakenOverFixedAsset($fixedAsset, '2026-05-31'))->toBe(0)
        ->and(bookTakenOverFixedAsset($fixedAsset, '2026-07-31'))->toBe(2)
        ->and($fixedAsset->refresh()->book_value)->toEqual(33400.5);
});

test('months of closed years are never booked', function (): void {
    $fixedAsset = createTakenOverFixedAsset([
        'acquired_at' => '2023-06-10',
        'externally_depreciated_until' => '2025-12-31',
        'acquisition_cost' => 36000,
        'opening_book_value' => 20500,
    ]);

    expect(bookTakenOverFixedAsset($fixedAsset, '2026-11-30'))->toBe(11)
        ->and(LedgerBooking::query()->min('booking_date'))->toStartWith('2026-01-31')
        ->and($fixedAsset->refresh()->book_value)->toEqual(15000);
});

test('changing the opening book value or its date regenerates the plan', function (): void {
    $fixedAsset = createTakenOverFixedAsset(['opening_book_value' => null]);

    expect($fixedAsset->depreciations()->count())->toBe(72)
        ->and($fixedAsset->book_value)->toEqual(34500);

    $fixedAsset = updateTakenOverFixedAsset($fixedAsset, ['opening_book_value' => 30000]);

    expect($fixedAsset->depreciations()->count())->toBe(69)
        ->and($fixedAsset->book_value)->toEqual(30000);

    $fixedAsset = updateTakenOverFixedAsset($fixedAsset, ['externally_depreciated_until' => '2026-06-30']);

    expect($fixedAsset->depreciations()->count())->toBe(68)
        ->and($fixedAsset->depreciations()->min('booking_date'))->toStartWith('2026-07-31')
        ->and($fixedAsset->book_value)->toEqual(30000);

    $fixedAsset = updateTakenOverFixedAsset($fixedAsset, ['opening_book_value' => null]);

    expect($fixedAsset->depreciations()->count())->toBe(72)
        ->and($fixedAsset->depreciations()->sum('amount'))->toEqual(36000)
        ->and($fixedAsset->book_value)->toEqual(34000);
});

test('the date cannot be cleared while an opening book value is set', function (): void {
    $fixedAsset = createTakenOverFixedAsset();

    expect(fn () => updateTakenOverFixedAsset($fixedAsset, ['externally_depreciated_until' => null]))
        ->toThrow(ValidationException::class)
        ->and($fixedAsset->refresh()->externally_depreciated_until->toDateString())->toBe('2026-05-31');
});

test('the opening book value is locked once a depreciation is booked', function (): void {
    $fixedAsset = createTakenOverFixedAsset();
    bookTakenOverFixedAsset($fixedAsset, '2026-06-30');

    $renamed = updateTakenOverFixedAsset($fixedAsset, ['name' => 'Renamed van', 'opening_book_value' => '34400.50']);

    expect($renamed->name)->toBe('Renamed van')
        ->and(fn () => updateTakenOverFixedAsset($fixedAsset, ['opening_book_value' => 20000]))
        ->toThrow(ValidationException::class)
        ->and(fn () => updateTakenOverFixedAsset($fixedAsset, ['opening_book_value' => null]))
        ->toThrow(ValidationException::class)
        ->and($fixedAsset->refresh()->opening_book_value)->toEqual(34400.5)
        ->and($fixedAsset->depreciations()->count())->toBe(69);
});

test('disposal books what is left of the opening book value', function (
    string $disposedAt,
    string $amount,
    string $revertedBookValue
): void {
    $fixedAsset = createTakenOverFixedAsset();

    $disposed = DisposeFixedAsset::make([
        'fixed_asset_id' => $fixedAsset->getKey(),
        'disposed_at' => $disposedAt,
        'disposal_ledger_account_id' => $this->disposalAccountId,
    ])
        ->validate()
        ->execute();

    expect($disposed->disposalLedgerBooking->amount)->toEqual($amount)
        ->and($disposed->book_value)->toEqual(0);

    $reverted = RevertFixedAssetDisposal::make(['fixed_asset_id' => $fixedAsset->getKey()])
        ->validate()
        ->execute();

    expect($reverted->disposed_at)->toBeNull()
        ->and($reverted->book_value)->toEqual($revertedBookValue);
})
    ->with([
        'in the last month depreciated elsewhere' => ['2026-05-10', '34400.50', '34400.50'],
        'after two booked months' => ['2026-07-10', '33400.50', '33900.50'],
    ]);

test('yearly rounding is off by default and regenerates the plan when switched', function (): void {
    $fixedAsset = createTakenOverFixedAsset([
        'acquired_at' => '2025-01-10',
        'externally_depreciated_until' => '2025-12-31',
        'opening_book_value' => 29999,
    ]);
    $bookValueAtYearEnd = fn (): string => $fixedAsset->depreciations()
        ->whereDate('booking_date', '2026-12-31')
        ->sole()
        ->getRawOriginal('book_value_after');

    expect($fixedAsset->is_rounded_yearly)->toBeFalse()
        ->and($bookValueAtYearEnd())->toEqual(23999);

    $fixedAsset = updateTakenOverFixedAsset($fixedAsset, ['is_rounded_yearly' => true]);

    // 16.67 % of 36000 = 6001.20
    expect($fixedAsset->is_rounded_yearly)->toBeTrue()
        ->and($bookValueAtYearEnd())->toEqual(23998);
});

test('yearly rounding is locked once a depreciation is booked', function (): void {
    $fixedAsset = createTakenOverFixedAsset();
    bookTakenOverFixedAsset($fixedAsset, '2026-06-30');

    expect(fn () => updateTakenOverFixedAsset($fixedAsset, ['is_rounded_yearly' => true]))
        ->toThrow(ValidationException::class)
        ->and($fixedAsset->refresh()->is_rounded_yearly)->toBeFalse();
});
