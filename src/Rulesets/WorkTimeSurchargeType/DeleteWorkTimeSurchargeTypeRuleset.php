<?php

namespace FluxErp\Rulesets\WorkTimeSurchargeType;

use FluxErp\Models\WorkTimeSurchargeType;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class DeleteWorkTimeSurchargeTypeRuleset extends FluxRuleset
{
    protected static ?string $model = WorkTimeSurchargeType::class;

    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => WorkTimeSurchargeType::class]),
            ],
        ];
    }
}
