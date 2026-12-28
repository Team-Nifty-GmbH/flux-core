<?php

namespace FluxErp\Models;

use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasTenantAssignment;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;

class SerialNumberRange extends FluxModel
{
    use Filterable, HasPackageFactory, HasTenantAssignment, HasUserModification, HasUuid, LogsActivity, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (SerialNumberRange $serialNumberRange): void {
            $serialNumberRange->unique_key = implode('.', [
                $serialNumberRange->model_type,
                $serialNumberRange->model_id,
                $serialNumberRange->type,
                $serialNumberRange->tenant_id,
            ]);
        });
    }

    // Public static methods
    public static function hasPermission(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return [
            'has_serial_number' => 'boolean',
        ];
    }

    // Relations
    public function model(): MorphTo
    {
        return $this->morphTo('model');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    // Public methods
    public function getCurrentStyled(): array|string|Translator|Application|null
    {
        return __(
            $this->prefix .
            str_pad((string) $this->current_number, $this->length ?? 0, '0', STR_PAD_LEFT) .
            $this->suffix,
            $this->variables()
        );
    }

    // Protected methods
    protected function variables(): array
    {
        $now = now(config('flux.display_timezone') ?? config('app.timezone'));
        $defaultAttributes = [
            'current_day' => $now->format('d'),
            'current_week' => $now->format('W'),
            'current_month' => $now->format('m'),
            'current_quarter' => (string) $now->quarter,
            'current_year' => $now->format('Y'),
            'current_year_short' => $now->format('y'),
        ];

        if (! $this->model_type) {
            return $defaultAttributes;
        }

        $modelInstance = app(morphed_model($this->model_type));
        $modelAttributes = array_fill_keys(
            array_merge(
                Schema::getColumnListing($modelInstance->getTable()),
                $modelInstance->getAppends()
            ),
            null
        );

        $modelRecordAttributes = $this->model()->first()?->toArray() ?? [];

        return array_filter(
            Arr::dot(array_merge($defaultAttributes, $modelAttributes, $modelRecordAttributes)),
            fn ($value) => is_string($value)
        );
    }
}
