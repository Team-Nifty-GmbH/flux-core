<?php

namespace FluxErp\Models;

use FluxErp\Casts\Money;
use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\SoftDeletes;
use FluxErp\Traits\Scout\Searchable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Number;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class ContactBankConnection extends FluxModel implements InteractsWithDataTables
{
    use Filterable, HasPackageFactory, HasUserModification, HasUuid, LogsActivity, Searchable, SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (ContactBankConnection $model): void {
            if ($model->isDirty('iban')) {
                $model->iban = str_replace(' ', '', strtoupper($model->iban));
            }

            foreach (['account_number', 'bank_code'] as $attribute) {
                if ($model->isDirty($attribute) && ! is_null($model->{$attribute})) {
                    $model->{$attribute} = preg_replace('/[\s-]+/', '', strtoupper($model->{$attribute}));
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'balance' => Money::class,
            'is_credit_account' => 'boolean',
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

    public function sepaMandates(): HasMany
    {
        return $this->hasMany(SepaMandate::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    // Public methods
    public function getAvatarUrl(): ?string
    {
        return $this->contact?->getAvatarUrl();
    }

    public function getDescription(): ?string
    {
        return is_null($this->balance) ? null : Number::currency($this->balance);
    }

    public function getLabel(): ?string
    {
        return $this->bank_name ?? __('Unknown');
    }

    public function getUrl(): ?string
    {
        return null;
    }
}
