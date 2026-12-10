<?php

namespace FluxErp\Actions\WageType;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\WageType;
use FluxErp\Rulesets\WageType\CreateWageTypeRuleset;

class CreateWageType extends FluxAction
{
    public static function models(): array
    {
        return [WageType::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateWageTypeRuleset::class;
    }

    public function performAction(): WageType
    {
        $wageType = app(WageType::class, ['attributes' => $this->getData()]);
        $wageType->save();

        return $wageType->refresh();
    }
}
