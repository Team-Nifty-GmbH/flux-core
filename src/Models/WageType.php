<?php

namespace FluxErp\Models;

use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WageType extends FluxModel
{
    use HasUserModification, HasUuid, SoftDeletes;

    protected static function booted(): void
    {
        static::saved(function (WageType $wageType): void {
            foreach (['is_base_salary', 'is_hourly_wage'] as $flag) {
                if (! $wageType->{$flag}) {
                    continue;
                }

                resolve_static(WageType::class, 'query')
                    ->whereKey(
                        resolve_static(WageType::class, 'query')
                            ->whereKeyNot($wageType->getKey())
                            ->where($flag, true)
                            ->lockForUpdate()
                            ->pluck('id')
                    )
                    ->update([$flag => false]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_base_salary' => 'boolean',
            'is_hourly_wage' => 'boolean',
        ];
    }

    public function salaryComponents(): HasMany
    {
        return $this->hasMany(SalaryComponent::class);
    }
}
