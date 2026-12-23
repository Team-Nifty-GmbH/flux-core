<?php

namespace FluxErp\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkTimeSurcharge extends FluxModel
{
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'is_tax_free' => 'boolean',
        ];
    }

    // Relations
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function workTime(): BelongsTo
    {
        return $this->belongsTo(WorkTime::class);
    }

    public function workTimeSurchargeType(): BelongsTo
    {
        return $this->belongsTo(WorkTimeSurchargeType::class)
            ->withTrashed();
    }
}
