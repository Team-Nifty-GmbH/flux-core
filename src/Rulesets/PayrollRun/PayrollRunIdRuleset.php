<?php

namespace FluxErp\Rulesets\PayrollRun;

use FluxErp\Models\PayrollRun;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class PayrollRunIdRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => PayrollRun::class]),
            ],
        ];
    }
}
