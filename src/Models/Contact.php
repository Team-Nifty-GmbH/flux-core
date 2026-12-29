<?php

namespace FluxErp\Models;

use Exception;
use FluxErp\Contracts\OffersPrinting;
use FluxErp\Contracts\Targetable;
use FluxErp\Models\Pivots\ContactDiscount;
use FluxErp\Models\Pivots\ContactDiscountGroup;
use FluxErp\Models\Pivots\ContactIndustry;
use FluxErp\Models\Pivots\ContactTenant;
use FluxErp\Models\Pivots\ProductSupplier;
use FluxErp\Models\Scopes\UserTenantScope;
use FluxErp\Support\Scout\ScoutCustomize;
use FluxErp\Traits\Model\CascadeSoftDeletes;
use FluxErp\Traits\Model\Categorizable;
use FluxErp\Traits\Model\Commentable;
use FluxErp\Traits\Model\Communicatable;
use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasDefaultTargetableColumns;
use FluxErp\Traits\Model\HasFrontendAttributes;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasRecordOrigin;
use FluxErp\Traits\Model\HasSerialNumberRange;
use FluxErp\Traits\Model\HasTenantAssignment;
use FluxErp\Traits\Model\HasTenants;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\Printable;
use FluxErp\Traits\Scout\Searchable;
use FluxErp\View\Printing\Contact\BalanceStatement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\File;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class Contact extends FluxModel implements HasMedia, InteractsWithDataTables, OffersPrinting, Targetable
{
    use CascadeSoftDeletes, Categorizable, Commentable, Communicatable, Filterable, HasDefaultTargetableColumns,
        HasFrontendAttributes, HasPackageFactory, HasRecordOrigin, HasSerialNumberRange, HasTenantAssignment,
        HasTenants, HasUserModification, HasUuid, InteractsWithMedia, LogsActivity, Printable, Searchable;

    public static string $iconName = 'users';

    protected array $cascadeDeletes = [
        'addresses',
    ];

    protected string $detailRouteName = 'contacts.id?';

    protected static function booted(): void
    {
        static::saving(function (Contact $contact): void {
            // reset to original
            if ($contact->wasChanged(['customer_number', 'creditor_number', 'debtor_number'])) {
                $contact->customer_number = $contact->getOriginal('customer_number');
                $contact->creditor_number = $contact->getOriginal('creditor_number');
                $contact->creditor_number = $contact->getOriginal('debtor_number');
            }

            if (! $contact->exists) {
                $contact->getSerialNumber(['customer_number', 'creditor_number', 'debtor_number']);
            }

            if ($contact->exists && $contact->isDirty(['vat_id', 'delivery_address_id', 'main_address_id'])) {
                $contact->vat_rate_id = $contact->getCountryTaxExemptionId();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'has_sensitive_reminder' => 'boolean',
            'has_delivery_lock' => 'boolean',
        ];
    }

    // Relations
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function approvalUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approval_user_id');
    }

    public function contactBankConnections(): HasMany
    {
        return $this->hasMany(ContactBankConnection::class);
    }

    public function country(): HasOneThrough
    {
        return $this->hasOneThrough(
            Country::class,
            Address::class,
            'id',
            'id',
            'main_address_id',
            'country_id'
        );
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function deliveryAddress(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'delivery_address_id');
    }

    public function discountGroups(): BelongsToMany
    {
        return $this->belongsToMany(DiscountGroup::class, 'contact_discount_group')
            ->using(ContactDiscountGroup::class);
    }

    public function discounts(): BelongsToMany
    {
        return $this->belongsToMany(Discount::class, 'contact_discount')
            ->using(ContactDiscount::class);
    }

    public function industries(): BelongsToMany
    {
        return $this->belongsToMany(Industry::class, 'contact_industry')
            ->using(ContactIndustry::class);
    }

    public function invoiceAddress(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'invoice_address_id');
    }

    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class);
    }

    public function mainAddress(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'main_address_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function paymentReminderAddress(): HasOne
    {
        return $this->hasOne(Address::class)
            ->where('is_payment_reminder_address', true);
    }

    public function paymentType(): BelongsTo
    {
        return $this->belongsTo(PaymentType::class);
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_supplier')
            ->using(ProductSupplier::class);
    }

    public function purchaseInvoices(): HasMany
    {
        return $this->hasMany(PurchaseInvoice::class);
    }

    public function rebateAgreements(): HasMany
    {
        return $this->hasMany(RebateAgreement::class);
    }

    public function sepaMandates(): HasMany
    {
        return $this->hasMany(SepaMandate::class);
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'contact_tenant')
            ->using(ContactTenant::class)
            ->withPivot('expense_ledger_account_id');
    }

    public function vatRate(): BelongsTo
    {
        return $this->belongsTo(VatRate::class);
    }

    public function workTimes(): HasMany
    {
        return $this->hasMany(WorkTime::class);
    }

    // Public methods
    public function expenseLedgerAccountIdFor(int $tenantId): ?int
    {
        return resolve_static(ContactTenant::class, 'query')
            ->where('contact_id', $this->getKey())
            ->where('tenant_id', $tenantId)
            ->value('expense_ledger_account_id')
            ?? resolve_static(LedgerAccount::class, 'query')
                ->withoutGlobalScope(UserTenantScope::class)
                ->whereKey($this->expense_ledger_account_id)
                ->where('tenant_id', $tenantId)
                ->value('id');
    }

    public function getAllDiscounts(): Collection
    {
        return $this->getAllDiscountsQuery()
            ->get()
            ->sortByDesc('discount')
            ->unique(fn ($item) => $item->model_id . $item->model_type . $item->is_percentage)
            ->values();
    }

    public function getAllDiscountsQuery(): Builder
    {
        $directDiscountsQuery = $this->discounts()
            ->select('discounts.*')
            ->where(function ($query): void {
                $query->whereNull('from')
                    ->orWhere('from', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('till')
                    ->orWhere('till', '>=', now());
            })
            ->getQuery();

        $discountsThroughGroupsQuery = $this->discountGroups()
            ->join(
                'discount_discount_group',
                'discount_groups.id',
                '=',
                'discount_discount_group.discount_group_id'
            )
            ->join('discounts', 'discounts.id', '=', 'discount_discount_group.discount_id')
            ->select('discounts.*')
            ->where('discount_groups.is_active', true)
            ->where(function ($query): void {
                $query->whereNull('from')
                    ->orWhere('from', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('till')
                    ->orWhere('till', '>=', now());
            })
            ->getQuery();

        return app(Discount::class)->newModelQuery()
            ->fromSub($directDiscountsQuery->union($discountsThroughGroupsQuery), 'union_sub');
    }

    /**
     * @throws Exception
     */
    public function getAvatarUrl(): ?string
    {
        return $this->getFirstMediaUrl('avatar', 'thumb') ?: static::icon()->getUrl();
    }

    public function getCountryTaxExemptionId(): ?int
    {
        $country = resolve_static(Address::class, 'query')
            ->whereKey($this->delivery_address_id ?? $this->main_address_id)
            ->with('country:id,tax_exemption_id,is_eu_country')
            ->first(['id', 'country_id'])
            ?->country;

        // EU deliveries are only tax exempt for customers with a VAT ID.
        if ($country?->tax_exemption_id && (! $country->is_eu_country || filled($this->vat_id))) {
            return $country->tax_exemption_id;
        }

        // Keep a manually chosen rate, drop one that came from a country.
        if ($this->vat_rate_id
            && resolve_static(Country::class, 'query')
                ->where('tax_exemption_id', $this->vat_rate_id)
                ->exists()
        ) {
            return null;
        }

        return $this->vat_rate_id;
    }

    public function getDescription(): ?string
    {
        return $this->mainAddress?->getDescription();
    }

    public function getEmailTemplateModelType(): ?string
    {
        return morph_alias(static::class);
    }

    public function getLabel(): ?string
    {
        return $this->mainAddress?->getLabel();
    }

    public function getPaymentTypeId(bool $isPurchase): ?int
    {
        return ($isPurchase ? $this->purchase_payment_type_id : null) ?? $this->payment_type_id;
    }

    public function getPrintViews(): array
    {
        return [
            'balance-statement' => BalanceStatement::class,
        ];
    }

    public function getUrl(): ?string
    {
        return $this->detailRoute();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')
            ->acceptsFile(function (File $file) {
                return str_starts_with($file->mimeType, 'image/');
            })
            ->useDisk('public')
            ->singleFile();
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }

    public function syncCountryTaxExemption(): void
    {
        $this->vat_rate_id = $this->getCountryTaxExemptionId();

        if ($this->isDirty('vat_rate_id')) {
            $this->save();
        }
    }

    public function toSearchableArray(): array
    {
        return ScoutCustomize::make($this)
            ->with('mainAddress')
            ->toSearchableArray();
    }
}
