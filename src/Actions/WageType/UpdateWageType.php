<?php

namespace FluxErp\Actions\WageType;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\WageType;
use FluxErp\Rulesets\WageType\UpdateWageTypeRuleset;

class UpdateWageType extends FluxAction
{
    public static function models(): array
    {
        return [WageType::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateWageTypeRuleset::class;
    }

    public function performAction(): WageType
    {
        $wageType = resolve_static(WageType::class, 'query')
            ->whereKey($this->getData('id'))
            ->firstOrFail();

        $wageType->fill($this->getData());
        $wageType->save();

        return $wageType->withoutRelations()->fresh();
    }
}
