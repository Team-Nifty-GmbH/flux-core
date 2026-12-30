<?php

namespace FluxErp\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;

class FailedJob extends FluxModel
{
    use MassPrunable;

    protected $guarded = [
        'id',
        'uuid',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'failed_at' => 'datetime',
        ];
    }

    // Public methods
    public function prunable(): Builder
    {
        // Without the config of this version (cached config) the default applies
        $days = (int) config('flux.failed_jobs.retention_days', 90);

        return static::query()
            ->when(
                $days > 0,
                fn (Builder $query) => $query->where('failed_at', '<', now()->subDays($days)),
                fn (Builder $query) => $query->whereRaw('1 = 0')
            );
    }
}
