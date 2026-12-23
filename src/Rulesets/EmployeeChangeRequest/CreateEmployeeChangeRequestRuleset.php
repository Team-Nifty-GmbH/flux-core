<?php

namespace FluxErp\Rulesets\EmployeeChangeRequest;

use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\Employee\UpdateEmployeeRuleset;
use FluxErp\Rulesets\FluxRuleset;
use Illuminate\Support\Arr;

class CreateEmployeeChangeRequestRuleset extends FluxRuleset
{
    public function rules(): array
    {
        $attributes = resolve_static(EmployeeChangeRequest::class, 'class')::CHANGEABLE_ATTRIBUTES;

        return array_merge(
            [
                'employee_id' => [
                    'required',
                    'integer',
                    app(ModelExists::class, ['model' => Employee::class]),
                ],
                'data' => 'required|array:' . implode(',', $attributes),
            ],
            Arr::prependKeysWith(
                Arr::only(app(UpdateEmployeeRuleset::class)->rules(), $attributes),
                'data.'
            )
        );
    }
}
