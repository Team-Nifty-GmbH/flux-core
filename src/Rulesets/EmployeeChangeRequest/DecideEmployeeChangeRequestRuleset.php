<?php

namespace FluxErp\Rulesets\EmployeeChangeRequest;

use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class DecideEmployeeChangeRequestRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => EmployeeChangeRequest::class])
                    ->where('state', EmployeeChangeRequestStateEnum::Pending),
            ],
            'comment' => 'nullable|string',
        ];
    }
}
