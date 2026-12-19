<?php

namespace FluxErp\Models;

use Carbon\CarbonInterface;
use FluxErp\Enums\SurchargeTypeEnum;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkTimeSurchargeType extends FluxModel
{
    use HasUserModification, HasUuid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'surcharge_type_enum' => SurchargeTypeEnum::class,
            'is_active' => 'boolean',
            'is_tax_free' => 'boolean',
        ];
    }

    // Relations
    public function workTimeSurcharges(): HasMany
    {
        return $this->hasMany(WorkTimeSurcharge::class);
    }

    // Public methods
    /**
     * Night surcharges stack on top of the day based ones (sunday, holiday, fixed date),
     * inside each of the two groups only the highest rate applies.
     */
    public function group(): string
    {
        return $this->surcharge_type_enum?->value === SurchargeTypeEnum::Night ? 'time' : 'day';
    }

    public function timeBoundaries(): array
    {
        return array_values(array_filter([
            $this->time_from ? substr($this->time_from, 0, 5) : null,
            $this->time_to ? substr($this->time_to, 0, 5) : null,
        ]));
    }

    public function appliesAt(CarbonInterface $moment, bool $isHoliday): bool
    {
        $appliesToDay = match ($this->surcharge_type_enum?->value) {
            SurchargeTypeEnum::Night => true,
            SurchargeTypeEnum::Sunday => $moment->isSunday(),
            SurchargeTypeEnum::Holiday => $isHoliday,
            SurchargeTypeEnum::Date => $moment->month === (int) $this->month && $moment->day === (int) $this->day,
            default => false,
        };

        if (! $appliesToDay) {
            return false;
        }

        $from = $this->time_from ? substr($this->time_from, 0, 5) : null;
        $to = $this->time_to ? substr($this->time_to, 0, 5) : null;

        if (is_null($from) || is_null($to) || $from === $to) {
            return true;
        }

        $time = $moment->format('H:i');

        // A window like 20:00 to 06:00 runs over midnight.
        return $from < $to
            ? $time >= $from && $time < $to
            : $time >= $from || $time < $to;
    }
}
