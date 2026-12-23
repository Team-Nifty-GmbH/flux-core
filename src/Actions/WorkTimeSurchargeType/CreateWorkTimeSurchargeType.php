<?php

namespace FluxErp\Actions\WorkTimeSurchargeType;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\WorkTimeSurchargeType;
use FluxErp\Rulesets\WorkTimeSurchargeType\CreateWorkTimeSurchargeTypeRuleset;

class CreateWorkTimeSurchargeType extends FluxAction
{
    public static function models(): array
    {
        return [WorkTimeSurchargeType::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateWorkTimeSurchargeTypeRuleset::class;
    }

    public function performAction(): WorkTimeSurchargeType
    {
        $workTimeSurchargeType = app(WorkTimeSurchargeType::class, ['attributes' => $this->data]);
        $workTimeSurchargeType->save();

        return $workTimeSurchargeType->fresh();
    }
}
