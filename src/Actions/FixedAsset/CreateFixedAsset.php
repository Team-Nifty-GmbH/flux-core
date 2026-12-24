<?php

namespace FluxErp\Actions\FixedAsset;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\DepreciationMethodEnum;
use FluxErp\Models\FixedAsset;
use FluxErp\Models\Tenant;
use FluxErp\Rulesets\FixedAsset\CreateFixedAssetRuleset;
use FluxErp\Traits\Action\ValidatesFixedAsset;

class CreateFixedAsset extends FluxAction
{
    use ValidatesFixedAsset;

    protected array $schedule = [];

    public static function models(): array
    {
        return [FixedAsset::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateFixedAssetRuleset::class;
    }

    public function performAction(): FixedAsset
    {
        $fixedAsset = app(FixedAsset::class, ['attributes' => $this->getData()]);
        $fixedAsset->save();

        $fixedAsset->depreciations()
            ->createMany($this->schedule);

        $fixedAsset->calculateBookValue()
            ->save();

        return $fixedAsset->refresh();
    }

    protected function prepareForValidation(): void
    {
        $this->data['tenant_id'] ??= resolve_static(Tenant::class, 'default')?->getKey();
        $this->data['depreciation_method_enum'] ??= DepreciationMethodEnum::Linear;
        $this->data['depreciation_starts_at'] ??= $this->getData('acquired_at');
        $this->data['residual_value'] ??= 0;
        $this->normalizeExternalDepreciation();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $fixedAsset = app(FixedAsset::class, ['attributes' => $this->getData()]);
        $this->schedule = $this->validateFixedAsset(
            $fixedAsset,
            array_keys($this->getData())
        );
        $this->ensureExternalDepreciationStated($fixedAsset);
    }
}
