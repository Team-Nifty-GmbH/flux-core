<?php

namespace FluxErp\Rulesets\VacationCarryoverRule;

use FluxErp\Models\EmployeeBalanceAdjustment;
use FluxErp\Rulesets\FluxRuleset;

class ApplyVacationCarryoverRuleset extends FluxRuleset
{
    protected static ?string $model = EmployeeBalanceAdjustment::class;

    public function rules(): array
    {
        return [
            'year' => [
                'nullable',
                'integer',
                'min:2000',
                'max:' . today(config('flux.display_timezone') ?? config('app.timezone'))->year,
            ],
        ];
    }
}
