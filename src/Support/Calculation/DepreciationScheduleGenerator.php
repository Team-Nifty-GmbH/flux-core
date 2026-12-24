<?php

namespace FluxErp\Support\Calculation;

use Carbon\Carbon;
use FluxErp\Enums\DepreciationMethodEnum;
use InvalidArgumentException;

class DepreciationScheduleGenerator
{
    protected int $scale = 2;

    public function generate(
        string|float|int $acquisitionCost,
        string|float|int $residualValue,
        int $usefulLifeMonths,
        string $method,
        Carbon $startsAt,
        string|float|int|null $openingBookValue = null,
        ?Carbon $externallyDepreciatedUntil = null,
        bool $isRoundedYearly = false,
    ): array {
        $acquisitionCost = $this->normalize($acquisitionCost);
        $bookValue = $acquisitionCost;
        $residualValue = $this->normalize($residualValue);
        $depreciable = bcsub($acquisitionCost, $residualValue, $this->scale);
        $firstMonth = $startsAt->copy()->startOfMonth();
        $remainingMonths = $usefulLifeMonths;
        $remaining = $depreciable;
        $monthly = null;

        if (! is_null($openingBookValue)) {
            if (is_null($externallyDepreciatedUntil)) {
                throw new InvalidArgumentException(
                    'The opening book value requires the date the asset has been depreciated elsewhere until.'
                );
            }

            $openingMonth = $externallyDepreciatedUntil->copy()
                ->startOfMonth()
                ->addMonth()
                ->max($firstMonth);
            $remainingMonths -= (int) $firstMonth->diffInMonths($openingMonth);
            $firstMonth = $openingMonth;
            $bookValue = $this->normalize($openingBookValue);
            $remaining = bcsub($bookValue, $residualValue, $this->scale);

            if (bccomp($remaining, '0', $this->scale) === -1) {
                throw new InvalidArgumentException('The opening book value cannot be lower than the residual value.');
            }

            if (bccomp($remaining, '0', $this->scale) === 0) {
                return [];
            }

            if ($remainingMonths < 1) {
                throw new InvalidArgumentException(
                    'The useful life leaves no months to depreciate the opening book value.'
                );
            }

            $monthly = $this->continuedMonthlyAmount(
                $depreciable,
                $usefulLifeMonths,
                $remaining,
                $remainingMonths
            );
        }

        // A memo value only stops the plan, it does not lower the rate
        $yearly = $this->yearlyAmount(
            bccomp($residualValue, '1', $this->scale) === 1 ? $depreciable : $acquisitionCost,
            $usefulLifeMonths
        );

        $amounts = match ($method) {
            DepreciationMethodEnum::Linear => $isRoundedYearly
                ? $this->yearlyRoundedAmounts($bookValue, $remaining, $remainingMonths, $yearly, $firstMonth)
                : $this->linearAmounts($remaining, $remainingMonths, $monthly),
            default => throw new InvalidArgumentException('The depreciation method is not supported.'),
        };

        $depreciations = [];

        foreach ($amounts as $index => $amount) {
            $bookValue = bcsub($bookValue, $amount, $this->scale);

            $depreciations[] = [
                'sequence' => $index + 1,
                'booking_date' => $firstMonth->copy()
                    ->addMonthsNoOverflow($index)
                    ->endOfMonth()
                    ->toDateString(),
                'amount' => $amount,
                'book_value_after' => $bookValue,
            ];
        }

        return $depreciations;
    }

    /**
     * The original monthly amount, or null to spread what remains when the last month could not absorb the difference.
     */
    protected function continuedMonthlyAmount(
        string $depreciable,
        int $usefulLifeMonths,
        string $remaining,
        int $remainingMonths
    ): ?string {
        $monthly = bcround(
            bcdiv($depreciable, (string) $usefulLifeMonths, $this->scale + 1),
            $this->scale
        );
        $deviation = bcsub($remaining, bcmul($monthly, (string) $remainingMonths, $this->scale), $this->scale);

        return bccomp(bcabs($deviation), $monthly, $this->scale) === -1 ? $monthly : null;
    }

    protected function linearAmounts(string $depreciable, int $months, ?string $monthly = null): array
    {
        $monthly ??= bcdiv($depreciable, (string) $months, $this->scale);

        if (bccomp($monthly, '0', $this->scale) !== 1) {
            throw new InvalidArgumentException(
                'The depreciable amount is too small for the useful life.'
            );
        }

        $amounts = array_fill(0, $months, $monthly);
        $amounts[$months - 1] = bcsub(
            $depreciable,
            bcmul($monthly, (string) ($months - 1), $this->scale),
            $this->scale
        );

        return $amounts;
    }

    protected function normalize(string|float|int $value): string
    {
        return bcadd(
            is_float($value) ? sprintf('%.10F', $value) : (string) $value,
            '0',
            $this->scale
        );
    }

    protected function yearlyAmount(string $depreciable, int $months): string
    {
        $rate = bcround(bcdiv('1200', (string) $months, 6), 2);

        return bcdiv(bcmul($depreciable, $rate, 10), '100', 10);
    }

    /**
     * Every calendar year depreciates a whole amount, the first one also takes the cents of the book value.
     */
    protected function yearlyRoundedAmounts(
        string $bookValue,
        string $remaining,
        int $months,
        string $yearly,
        Carbon $firstMonth
    ): array {
        $deviation = bcsub($remaining, bcdiv(bcmul($yearly, (string) $months, 10), '12', 10), 10);

        // The last month absorbs one monthly amount. Rounding 44.60 to 45 a year adds up as well, so every
        // remaining year allows another half a unit.
        $tolerance = bcadd(bcdiv($yearly, '12', 10), bcdiv((string) $months, '24', 10), 10);

        if (bccomp(bcabs($deviation), $tolerance, $this->scale) !== -1) {
            $yearly = $this->yearlyAmount($remaining, $months);
        }

        $monthly = bcdiv(bcround($yearly, 0), '12', 4);

        if (bccomp($monthly, '0', 4) !== 1) {
            throw new InvalidArgumentException(
                'The depreciable amount is too small for the useful life.'
            );
        }

        $amounts = [];
        $offset = 0;

        while ($offset < $months && bccomp($remaining, '0', $this->scale) === 1) {
            $monthsInYear = min(
                13 - $firstMonth->copy()->addMonthsNoOverflow($offset)->month,
                $months - $offset
            );
            $yearTotal = $remaining;

            if ($offset + $monthsInYear < $months) {
                $yearTotal = bcadd(
                    bcsub($bookValue, bcfloor($bookValue), $this->scale),
                    bcround(bcdiv(bcmul($yearly, (string) $monthsInYear, 10), '12', 10), 0),
                    $this->scale
                );
                $yearTotal = bccomp($yearTotal, $remaining, $this->scale) === 1 ? $remaining : $yearTotal;
            }

            $depreciated = '0';

            for ($i = 1; $i <= $monthsInYear; $i++) {
                $total = bcmul($monthly, (string) $i, $this->scale);

                if ($i === $monthsInYear || bccomp($total, $yearTotal, $this->scale) === 1) {
                    $total = $yearTotal;
                }

                // Months without an amount are left out, their offset keeps the dates of the others
                if (bccomp($total, $depreciated, $this->scale) === 1) {
                    $amounts[$offset + $i - 1] = bcsub($total, $depreciated, $this->scale);
                }

                $depreciated = $total;
            }

            $bookValue = bcsub($bookValue, $yearTotal, $this->scale);
            $remaining = bcsub($remaining, $yearTotal, $this->scale);
            $offset += $monthsInYear;
        }

        return $amounts;
    }
}
