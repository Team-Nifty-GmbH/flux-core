<?php

namespace FluxErp\Rulesets\SalaryComponent;

use FluxErp\Enums\PaymentIntervalEnum;
use FluxErp\Models\SalaryComponent;
use FluxErp\Models\WageType;
use FluxErp\Rules\EnumRule;
use FluxErp\Rules\ModelExists;
use FluxErp\Rules\Numeric;
use FluxErp\Rulesets\FluxRuleset;

class UpdateSalaryComponentRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => SalaryComponent::class]),
            ],
            'wage_type_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, [
                    'model' => WageType::class,
                    'subject' => SalaryComponent::class,
                ])
                    ->where('is_active', true),
            ],
            'name' => 'sometimes|required|string|max:255',
            'amount' => [
                'sometimes',
                'required',
                app(Numeric::class),
            ],
            'payment_interval' => [
                'sometimes',
                'required',
                'string',
                app(EnumRule::class, ['type' => PaymentIntervalEnum::class]),
            ],
            'valid_from' => 'nullable|date',
            'valid_until' => 'nullable|date|after_or_equal:valid_from',
        ];
    }
}
