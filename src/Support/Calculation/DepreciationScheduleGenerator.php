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
    ): array {
        $acquisitionCost = $this->normalize($acquisitionCost);
        $depreciable = bcsub($acquisitionCost, $this->normalize($residualValue), $this->scale);

        $amounts = match ($method) {
            DepreciationMethodEnum::Linear => $this->linearAmounts($depreciable, $usefulLifeMonths),
            default => throw new InvalidArgumentException('The depreciation method is not supported.'),
        };

        $firstMonth = $startsAt->copy()->startOfMonth();
        $bookValue = $acquisitionCost;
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

    protected function linearAmounts(string $depreciable, int $months): array
    {
        $monthly = bcdiv($depreciable, (string) $months, $this->scale);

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
}
