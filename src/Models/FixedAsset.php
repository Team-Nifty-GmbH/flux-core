<?php

namespace FluxErp\Models;

use FluxErp\Casts\Money;
use FluxErp\Enums\DepreciationMethodEnum;
use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasFrontendAttributes;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasTenantAssignment;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class FixedAsset extends FluxModel implements InteractsWithDataTables
{
    use Filterable, HasFrontendAttributes, HasPackageFactory, HasTenantAssignment, HasUserModification, HasUuid,
        SoftDeletes;

    protected ?string $detailRouteName = 'accounting.fixed-assets.id';

    public static function ownsLedgerBookingSource(?string $type): bool
    {
        return filled($type)
            && is_a(
                morphed_model($type) ?? $type,
                resolve_static(FixedAsset::class, 'class'),
                true
            );
    }

    protected function casts(): array
    {
        return [
            'acquired_at' => 'date',
            'depreciation_starts_at' => 'date',
            'externally_depreciated_until' => 'date',
            'disposed_at' => 'date',
            'reversed_until' => 'date',
            'acquisition_cost' => Money::class,
            'residual_value' => Money::class,
            'opening_book_value' => Money::class,
            'book_value' => Money::class,
            'depreciation_method_enum' => DepreciationMethodEnum::class,
            'useful_life_months' => 'integer',
            'is_rounded_yearly' => 'boolean',
        ];
    }

    // Relations
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function depreciationLedgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'depreciation_ledger_account_id');
    }

    public function depreciations(): HasMany
    {
        return $this->hasMany(FixedAssetDepreciation::class);
    }

    public function disposalLedgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'disposal_ledger_account_id');
    }

    public function disposalLedgerBooking(): BelongsTo
    {
        return $this->belongsTo(LedgerBooking::class, 'disposal_ledger_booking_id');
    }

    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class);
    }

    public function ledgerBookings(): MorphMany
    {
        return $this->morphMany(LedgerBooking::class, 'source');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderPosition(): BelongsTo
    {
        return $this->belongsTo(OrderPosition::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    // Public methods
    public function calculateBookValue(): static
    {
        $this->book_value = bcsub(
            bcsub(
                (string) (
                    data_get($this->getAttributes(), 'opening_book_value')
                    ?? data_get($this->getAttributes(), 'acquisition_cost')
                ),
                (string) $this->depreciations()
                    ->depreciated()
                    ->sum('amount'),
                2
            ),
            (string) $this->disposalLedgerBooking()->sum('amount'),
            2
        );

        return $this;
    }

    public function determineBookingDate(Carbon $date): Carbon
    {
        return $this->reversed_until?->gte($date) ? today() : $date;
    }

    public function getAvatarUrl(): ?string
    {
        return null;
    }

    public function getDescription(): ?string
    {
        return $this->number;
    }

    public function getLabel(): ?string
    {
        return $this->name;
    }

    public function getUrl(): ?string
    {
        return $this->detailRoute();
    }

    public function hasBookedDepreciations(): bool
    {
        return $this->depreciations()
            ->booked()
            ->exists();
    }

    // Scopes
    protected function scopeDisposedBefore(Builder $query, string $column): void
    {
        $query->whereRaw(sprintf(
            'LAST_DAY(%s) < %s',
            $query->getGrammar()->wrap($this->qualifyColumn('disposed_at')),
            $query->getGrammar()->wrap($column)
        ));
    }

    protected function scopeExternallyDepreciatedAt(Builder $query, string $column): void
    {
        $query->whereColumn($this->qualifyColumn('externally_depreciated_until'), '>=', $column);
    }
}
