<?php

namespace FluxErp\Rulesets\WorkTimeSurchargeType;

use FluxErp\Enums\SurchargeTypeEnum;
use FluxErp\Models\WorkTimeSurchargeType;
use FluxErp\Rules\EnumRule;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class UpdateWorkTimeSurchargeTypeRuleset extends FluxRuleset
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
            'name' => 'sometimes|required|string|max:255',
            'code' => 'nullable|string|max:255',
            'surcharge_type_enum' => [
                'sometimes',
                'required',
                app(EnumRule::class, ['type' => SurchargeTypeEnum::class]),
            ],
            'percentage' => 'sometimes|required|numeric|min:0|max:1000',
            'time_from' => 'required_if:surcharge_type_enum,' . SurchargeTypeEnum::Night . '|required_with:time_to|nullable|date_format:H:i',
            'time_to' => 'required_if:surcharge_type_enum,' . SurchargeTypeEnum::Night . '|required_with:time_from|nullable|date_format:H:i',
            'month' => 'required_if:surcharge_type_enum,' . SurchargeTypeEnum::Date . '|nullable|integer|min:1|max:12',
            'day' => 'required_if:surcharge_type_enum,' . SurchargeTypeEnum::Date . '|nullable|integer|min:1|max:31',
            'is_active' => 'boolean',
            'is_tax_free' => 'boolean',
        ];
    }
}
