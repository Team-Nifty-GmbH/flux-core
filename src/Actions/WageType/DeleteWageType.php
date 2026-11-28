<?php

namespace FluxErp\Actions\WageType;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\WageType;
use FluxErp\Rulesets\WageType\DeleteWageTypeRuleset;

class DeleteWageType extends FluxAction
{
    public static function models(): array
    {
        return [WageType::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteWageTypeRuleset::class;
    }

    public function performAction(): ?bool
    {
        return resolve_static(WageType::class, 'query')
            ->whereKey($this->getData('id'))
            ->firstOrFail()
            ->delete();
    }
}
