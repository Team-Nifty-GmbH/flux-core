<?php

namespace FluxErp\Models;

use FluxErp\Contracts\HasMediaForeignKey;
use FluxErp\Traits\Model\Commentable;
use FluxErp\Traits\Model\Communicatable;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasTags;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\NormalizesBankAccount;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\HasMedia;

class PurchaseInvoice extends FluxModel implements HasMedia, HasMediaForeignKey
{
    use Commentable, Communicatable, HasPackageFactory, HasTags, HasUserModification, HasUuid, InteractsWithMedia,
        LogsActivity, NormalizesBankAccount, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (PurchaseInvoice $model): void {
            $model->invoice_date = $model->invoice_date ?: now()->toDateString();
        });

        static::saving(function (PurchaseInvoice $model): void {
            if ($model->isDirty('iban') && is_string($model->iban)) {
                $model->iban = str_replace(' ', '', strtoupper($model->iban));
            }
        });
    }

    // Public static methods
    public static function mediaReplaced(int|string|null $oldMediaId, int|string|null $newMediaId): void
    {
        static::query()
            ->where('media_id', $oldMediaId)
            ->update(['media_id' => $newMediaId]);
    }

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'payment_target_date' => 'date',
            'payment_discount_target_date' => 'date',
            'total_gross_price' => 'decimal:2',
            'is_net' => 'boolean',
        ];
    }

    // Relations
    public function bankCountry(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'bank_country_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'media_id');
    }

    public function layOutUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lay_out_user_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderType(): BelongsTo
    {
        return $this->belongsTo(OrderType::class);
    }

    public function paymentType(): BelongsTo
    {
        return $this->belongsTo(PaymentType::class);
    }

    public function purchaseInvoicePositions(): HasMany
    {
        return $this->hasMany(PurchaseInvoicePosition::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    // Public methods
    public function allowsMediaAccess(): bool
    {
        return user_can_access_route('accounting.purchase-invoices')
            && auth()->user()->canAccessTenant($this->tenant_id);
    }

    public function calculateTotalGrossPrice(bool $roundPerVatRate = false): ?string
    {
        $vatRates = resolve_static(VatRate::class, 'query')
            ->withTrashed()
            ->pluck('rate_percentage', 'id')
            ->toArray();

        return $this->purchaseInvoicePositions
            ?->groupBy(fn (PurchaseInvoicePosition $position) => $position->vat_rate_id ?? '')
            ->reduce(
                function (string $carry, Collection $positions, int|string $vatRateId) use ($vatRates, $roundPerVatRate): string {
                    $total = $positions->reduce(
                        fn (string $sum, PurchaseInvoicePosition $position): string => bcadd($sum, $position->total_price),
                        '0'
                    );
                    $vat = $this->is_net
                        ? bcsub(net_to_gross($total, data_get($vatRates, $vatRateId)), $total)
                        : '0';

                    return bcadd($carry, bcadd($total, $roundPerVatRate ? bcround($vat, 2) : $vat));
                },
                '0'
            );
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('purchase_invoice')
            ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/xml', 'text/xml'])
            ->singleFile();
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }
}
