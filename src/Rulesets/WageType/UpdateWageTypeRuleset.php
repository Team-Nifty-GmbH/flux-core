<?php

namespace FluxErp\Rulesets\WageType;

use FluxErp\Models\WageType;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class UpdateWageTypeRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => WageType::class]),
            ],
            'name' => 'sometimes|required|string|max:255',
            'code' => 'nullable|string|max:255',
            'is_active' => 'boolean',
            'is_base_salary' => 'boolean',
            'is_hourly_wage' => 'boolean',
        ];
    }
}
