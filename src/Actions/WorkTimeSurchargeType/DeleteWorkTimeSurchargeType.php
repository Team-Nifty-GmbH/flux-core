<?php

namespace FluxErp\Actions\WorkTimeSurchargeType;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\WorkTimeSurchargeType;
use FluxErp\Rulesets\WorkTimeSurchargeType\DeleteWorkTimeSurchargeTypeRuleset;

class DeleteWorkTimeSurchargeType extends FluxAction
{
    public static function models(): array
    {
        return [WorkTimeSurchargeType::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteWorkTimeSurchargeTypeRuleset::class;
    }

    public function performAction(): ?bool
    {
        return resolve_static(WorkTimeSurchargeType::class, 'query')
            ->whereKey($this->getData('id'))
            ->first()
            ->delete();
    }
}
