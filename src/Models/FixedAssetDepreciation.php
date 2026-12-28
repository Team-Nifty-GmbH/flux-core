<?php

namespace FluxErp\Models;

use FluxErp\Casts\Money;
use FluxErp\Models\Scopes\FixedAssetDepreciationInheritsFixedAssetTenantScope;
use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FixedAssetDepreciation extends FluxModel
{
    use Filterable, HasPackageFactory, HasUserModification, HasUuid;

    protected static function booted(): void
    {
        static::addGlobalScope(app(FixedAssetDepreciationInheritsFixedAssetTenantScope::class));
    }

    protected function casts(): array
    {
        return [
            'booking_date' => 'date',
            'amount' => Money::class,
            'book_value_after' => Money::class,
        ];
    }

    // Relations
    public function fixedAsset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class);
    }

    public function ledgerBooking(): BelongsTo
    {
        return $this->belongsTo(LedgerBooking::class);
    }

    // Scopes
    protected function scopeBeforeDisposal(Builder $query): void
    {
        $query->whereDoesntHave(
            'fixedAsset',
            fn (Builder $query): Builder => $query->disposedBefore($this->qualifyColumn('booking_date'))
        );
    }

    protected function scopeBooked(Builder $query): void
    {
        $query->whereNotNull($this->qualifyColumn('ledger_booking_id'));
    }

    protected function scopeDepreciated(Builder $query): void
    {
        $query->where(fn (Builder $query): Builder => $query
            ->booked()
            ->orWhereHas(
                'fixedAsset',
                fn (Builder $query): Builder => $query->externallyDepreciatedAt(
                    $this->qualifyColumn('booking_date')
                )
            )
        );
    }

    protected function scopeUndepreciated(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('ledger_booking_id'))
            ->whereDoesntHave(
                'fixedAsset',
                fn (Builder $query): Builder => $query->externallyDepreciatedAt(
                    $this->qualifyColumn('booking_date')
                )
            );
    }
}
