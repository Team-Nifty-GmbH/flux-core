<?php

namespace FluxErp\Support\Metrics;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Support\Metrics\Results\Result;
use FluxErp\Traits\Livewire\Widget\HasTrendExpressions;
use InvalidArgumentException;

class Trend extends Metric
{
    use HasTrendExpressions;

    protected string $unit;

    public function avg(string $column, ?string $unit = null): Result
    {
        return $this->setType('avg', $column, $unit);
    }

    public function count(string $column = '*', ?string $unit = null): Result
    {
        return $this->setType('count', $column, $unit);
    }

    public function max(string $column, ?string $unit = null): Result
    {
        return $this->setType('max', $column, $unit);
    }

    public function min(string $column, ?string $unit = null): Result
    {
        return $this->setType('min', $column, $unit);
    }

    public function sum(string $column, ?string $unit = null): Result
    {
        return $this->setType('sum', $column, $unit);
    }

    protected function getEndingDate(): CarbonImmutable
    {
        if ($this->endingDate) {
            return $this->endingDate;
        }

        if (
            $timeFrameRange = resolve_static(
                TimeFrameEnum::class,
                'getRange',
                ['case' => $this->getRange()]
            )
        ) {
            return $timeFrameRange[1];
        }

        return CarbonImmutable::now();
    }

    protected function getExpression(): string
    {
        $grammar = $this->query->getQuery()->getGrammar();
        $driver = $this->query->getConnection()->getDriverName();
        $dateColumn = $grammar->wrap($this->getDateColumn());

        if (static::hasMacro($driver)) {
            return static::$driver($dateColumn, $this->unit);
        }

        return $this->getTrendExpression($driver, $dateColumn, $this->unit);
    }

    protected function getFormat(): string
    {
        return $this->getTrendFormat($this->unit);
    }

    protected function getStartingDate(): CarbonImmutable
    {
        if ($this->startingDate) {
            return $this->startingDate;
        }

        if (
            $timeFrameRange = resolve_static(
                TimeFrameEnum::class,
                'getRange',
                ['case' => $this->getRange()]
            )
        ) {
            return $timeFrameRange[0];
        }

        $now = CarbonImmutable::now();

        return match ($this->unit) {
            'year' => $now->subYearsWithoutOverflow()
                ->firstOfYear()
                ->setTime(0, 0),
            'month' => $now->subMonthsWithoutOverflow()
                ->firstOfMonth()
                ->setTime(0, 0),
            'week' => $now->subWeeks()
                ->startOfWeek()
                ->setTime(0, 0),
            'day' => $now->subDays()
                ->setTime(0, 0),
            'hour' => $now->subHours(),
            'minute' => $now->subMinutes(),
            default => throw new InvalidArgumentException('Invalid unit: ' . $this->unit),
        };
    }

    protected function resolve(): Result
    {
        $dateColumn = $this->getDateColumn();
        $startingDate = $this->getStartingDate();
        $endingDate = $this->getEndingDate();

        $expression = $this->getExpression();
        $column = $this->query->getQuery()->getGrammar()->wrap($this->column);

        $results = $this->query
            ->selectRaw("$expression as date_result, $this->type($column) as result")
            ->whereBetween($dateColumn, [$startingDate, $endingDate])
            ->groupBy('date_result')
            ->get()
            ->mapWithKeys(fn (mixed $result) => [
                $result['date_result'] => $this->transformResult($result['result']),
            ])
            ->toArray();

        $periods = collect(CarbonPeriod::create(
            $this->getTrendPeriodStart($startingDate, $this->unit),
            '1 ' . $this->unit,
            $endingDate
        ))
            ->mapWithKeys(fn (CarbonInterface $date) => [
                $date->format($this->getFormat()) => 0,
            ])
            ->toArray();

        $data = collect(array_replace($periods, $results))
            ->take(-count($periods))
            ->toArray();

        $growth = count($data) < 2
            ? null
            : $this->growthRateType->getValue(previousValue: prev($data), currentValue: end($data));

        return Result::make(
            array_values($data),
            array_keys($data),
            $growth
        );
    }

    protected function setType(string $type, string $column, ?string $unit = null): Result
    {
        if (
            is_null($unit)
            && ! $unit = resolve_static(TimeFrameEnum::class, 'getUnit', ['case' => $this->getRange()])
        ) {
            $diff = $this->startingDate?->diffInDays($this->endingDate ?? now()->addCenturies(2));

            // Ranges starting on a calendar boundary keep a finer unit, but only up to a
            // length that leaves a readable number of buckets.
            $unit = match (true) {
                $this->startingDate?->isStartOfYear() && $diff > 92 && $diff <= 1827 => 'month',
                $this->startingDate?->isStartOfQuarter() && $diff > 31 && $diff <= 366 => 'week',
                ($this->startingDate?->isStartOfMonth() && $diff <= 92) || $diff <= 31 => 'day',
                $diff <= 92 => 'week',
                $diff <= 365 || ($this->startingDate?->isStartOfMonth() && $diff <= 1827) => 'month',
                default => 'year',
            };
        }

        $this->type = $type;
        $this->unit = $unit;
        $this->column = $column;

        return $this->resolve();
    }
}
