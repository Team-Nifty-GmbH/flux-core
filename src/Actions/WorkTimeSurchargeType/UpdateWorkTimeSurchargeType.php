<?php

namespace FluxErp\Actions\WorkTimeSurchargeType;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\WorkTimeSurchargeType;
use FluxErp\Rulesets\WorkTimeSurchargeType\UpdateWorkTimeSurchargeTypeRuleset;
use Illuminate\Database\Eloquent\Model;

class UpdateWorkTimeSurchargeType extends FluxAction
{
    public static function models(): array
    {
        return [WorkTimeSurchargeType::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateWorkTimeSurchargeTypeRuleset::class;
    }

    public function performAction(): Model
    {
        $workTimeSurchargeType = resolve_static(WorkTimeSurchargeType::class, 'query')
            ->whereKey($this->data['id'])
            ->first();

        $workTimeSurchargeType->fill($this->data);
        $workTimeSurchargeType->save();

        return $workTimeSurchargeType->withoutRelations()->fresh();
    }
}
