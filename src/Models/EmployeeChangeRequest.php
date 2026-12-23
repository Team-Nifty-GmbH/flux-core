<?php

namespace FluxErp\Models;

use BackedEnum;
use DateTimeInterface;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeChangeRequest extends FluxModel
{
    use HasUserModification, HasUuid;

    public const array CHANGEABLE_ATTRIBUTES = [
        'salutation',
        'firstname',
        'lastname',
        'date_of_birth',
        'place_of_birth',
        'nationality',
        'confession',
        'street',
        'zip',
        'city',
        'country_id',
        'phone',
        'phone_mobile',
        'email',
        'social_security_number',
        'tax_identification_number',
        'health_insurance',
        'health_insurance_member_number',
        'iban',
        'account_holder',
        'bank_name',
        'bic',
        'number_of_children',
    ];

    public static function currentValues(Employee $employee, array $attributes): array
    {
        return collect($attributes)
            ->mapWithKeys(fn (string $attribute): array => [
                $attribute => static::normalizeValue(
                    $attribute,
                    $employee->getAttribute($attribute)
                ),
            ])
            ->all();
    }

    public static function normalizeValue(string $attribute, mixed $value): ?string
    {
        $value = match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            $value instanceof BackedEnum => $value->value,
            is_object($value) && property_exists($value, 'value') => $value->value,
            default => $value,
        };
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return $attribute === 'iban'
            ? resolve_static(Employee::class, 'normalizeIban', ['iban' => $value])
            : $value;
    }

    protected function casts(): array
    {
        return [
            'data' => 'encrypted:array',
            'previous_data' => 'encrypted:array',
            'state' => EmployeeChangeRequestStateEnum::class,
            'decided_at' => 'datetime',
        ];
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
