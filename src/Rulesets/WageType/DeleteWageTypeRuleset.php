<?php

namespace FluxErp\Rulesets\WageType;

use FluxErp\Models\WageType;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class DeleteWageTypeRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => WageType::class]),
            ],
        ];
    }
}
