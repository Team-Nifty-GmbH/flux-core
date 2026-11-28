<?php

namespace FluxErp\Rulesets\WageType;

use FluxErp\Rulesets\FluxRuleset;

class CreateWageTypeRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:255',
            'is_active' => 'boolean',
        ];
    }
}
