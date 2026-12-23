<?php

namespace FluxErp\Models;

use Carbon\CarbonInterface;
use FluxErp\Contracts\ExcludedFromSearch;
use FluxErp\Enums\PaymentIntervalEnum;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalaryComponent extends FluxModel implements ExcludedFromSearch
{
    use HasUserModification, HasUuid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'payment_interval' => PaymentIntervalEnum::class,
            'valid_from' => 'date:Y-m-d',
            'valid_until' => 'date:Y-m-d',
        ];
    }

    // Relations
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function wageType(): BelongsTo
    {
        return $this->belongsTo(WageType::class);
    }

    // Public methods
    public function getAmountForMonth(CarbonInterface $month): ?string
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();

        if ($this->valid_from?->isAfter($end) || $this->valid_until?->isBefore($start)) {
            return null;
        }

        return match ($this->payment_interval) {
            PaymentIntervalEnum::Once => $this->valid_from?->between($start, $end)
                ? $this->amount
                : null,
            PaymentIntervalEnum::Quarterly, PaymentIntervalEnum::Annual => (int) abs(
                ($this->valid_from ?? $this->created_at)
                    ->copy()
                    ->startOfMonth()
                    ->diffInMonths($start)
            ) % (12 / $this->payment_interval->paymentsPerYear()) === 0
                ? $this->amount
                : null,
            default => $this->getMonthlyAmount(),
        };
    }

    public function getMonthlyAmount(): string
    {
        return bcdiv(bcmul($this->amount, $this->payment_interval->paymentsPerYear()), 12);
    }
}
