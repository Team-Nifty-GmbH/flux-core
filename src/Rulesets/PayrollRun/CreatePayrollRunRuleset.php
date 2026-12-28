<?php

namespace FluxErp\Rulesets\PayrollRun;

use FluxErp\Models\Tenant;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class CreatePayrollRunRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'tenant_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Tenant::class]),
            ],
            'period' => 'required|date',
        ];
    }
}
