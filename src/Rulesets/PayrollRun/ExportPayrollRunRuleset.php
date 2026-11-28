<?php

namespace FluxErp\Rulesets\PayrollRun;

use FluxErp\Support\Payroll\PayrollTargetManager;
use Illuminate\Validation\Rule;

class ExportPayrollRunRuleset extends PayrollRunIdRuleset
{
    public function rules(): array
    {
        return array_merge(
            parent::rules(),
            [
                'payroll_target' => [
                    'required',
                    'string',
                    Rule::in(array_keys(app(PayrollTargetManager::class)->all())),
                ],
            ]
        );
    }
}
