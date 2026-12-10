<?php

namespace FluxErp\Rulesets\SalaryComponent;

use FluxErp\Enums\PaymentIntervalEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\WageType;
use FluxErp\Rules\EnumRule;
use FluxErp\Rules\ModelExists;
use FluxErp\Rules\Numeric;
use FluxErp\Rulesets\FluxRuleset;

class CreateSalaryComponentRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'employee_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Employee::class]),
            ],
            'wage_type_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => WageType::class])->where('is_active', true),
            ],
            'name' => 'required|string|max:255',
            'amount' => [
                'required',
                app(Numeric::class),
            ],
            'payment_interval' => [
                'required',
                'string',
                app(EnumRule::class, ['type' => PaymentIntervalEnum::class]),
            ],
            'valid_from' => 'required_if:payment_interval,once,quarterly,annual|nullable|date',
            'valid_until' => 'nullable|date|after_or_equal:valid_from',
        ];
    }
}
