<?php

namespace FluxErp\Models;

use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;

class PayrollRun extends FluxModel implements HasMedia
{
    use HasUserModification, HasUuid, InteractsWithMedia;

    protected function casts(): array
    {
        return [
            'period' => 'date:Y-m-d',
            'state' => PayrollRunStateEnum::class,
            'closed_at' => 'datetime',
            'exported_at' => 'datetime',
        ];
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollRunLine::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('exports');
    }
}
