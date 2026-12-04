<?php

namespace FluxErp\Rulesets\PaymentRun;

use FluxErp\Enums\PaymentRunTypeEnum;
use FluxErp\Models\PaymentRun;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class ExportForeignTransferFileRuleset extends FluxRuleset
{
    protected static ?string $model = PaymentRun::class;

    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => PaymentRun::class])
                    ->where('payment_run_type_enum', PaymentRunTypeEnum::ForeignTransfer),
            ],
        ];
    }
}
