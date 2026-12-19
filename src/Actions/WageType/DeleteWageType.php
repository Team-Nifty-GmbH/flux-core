<?php

namespace FluxErp\Actions\WageType;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\SalaryComponent;
use FluxErp\Models\WageType;
use FluxErp\Rulesets\WageType\DeleteWageTypeRuleset;
use Illuminate\Validation\ValidationException;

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

    protected function validateData(): void
    {
        parent::validateData();

        if (resolve_static(SalaryComponent::class, 'query')
            ->where('wage_type_id', $this->getData('id'))
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'id' => [__('The wage type is still used by salary components.')],
            ])
                ->errorBag('deleteWageType');
        }
    }
}
