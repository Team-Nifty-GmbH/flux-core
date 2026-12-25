<?php

namespace FluxErp\Models;

use FluxErp\Contracts\ExcludedFromSearch;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Traits\Model\HasTenantAssignment;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;

class PayrollRun extends FluxModel implements ExcludedFromSearch, HasMedia
{
    use HasTenantAssignment, HasUserModification, HasUuid, InteractsWithMedia;

    protected function casts(): array
    {
        return [
            'period' => 'date:Y-m-d',
            'state' => PayrollRunStateEnum::class,
            'closed_at' => 'datetime',
            'exported_at' => 'datetime',
        ];
    }

    public function absences(): HasMany
    {
        return $this->hasMany(PayrollRunAbsence::class);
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

    public function allowsMediaAccess(): bool
    {
        return user_can_access_route('human-resources.payroll-runs.show');
    }

    public function employeeQuery(): Builder
    {
        return resolve_static(Employee::class, 'query')
            ->where('tenant_id', $this->tenant_id)
            ->where(fn (Builder $query) => $query->whereNull('employment_date')
                ->orWhere(
                    'employment_date',
                    '<=',
                    $this->period
                        ->endOfMonth()
                        ->toDateString()
                )
            )
            ->where(fn (Builder $query) => $query->whereNull('termination_date')
                ->orWhere(
                    'termination_date',
                    '>=',
                    $this->period
                        ->startOfMonth()
                        ->toDateString()
                )
            );
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('exports')
            ->useDisk('local')
            ->readOnly();
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }
}
