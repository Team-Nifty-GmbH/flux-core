<?php

namespace FluxErp\Actions\WorkTimeSurchargeType;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\SurchargeTypeEnum;
use FluxErp\Models\WorkTimeSurchargeType;
use FluxErp\Rulesets\WorkTimeSurchargeType\UpdateWorkTimeSurchargeTypeRuleset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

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

    protected function validateData(): void
    {
        parent::validateData();

        // The window is checked on the merged state, so a partial update cannot leave half of it.
        $workTimeSurchargeType = resolve_static(WorkTimeSurchargeType::class, 'query')
            ->whereKey($this->getData('id'))
            ->first(['id', 'surcharge_type_enum', 'time_from', 'time_to']);
        $workTimeSurchargeType->fill(
            array_intersect_key($this->getData(), array_flip(['surcharge_type_enum', 'time_from', 'time_to']))
        );

        $hasFrom = filled($workTimeSurchargeType->time_from);
        $hasTo = filled($workTimeSurchargeType->time_to);
        $isNight = $workTimeSurchargeType->surcharge_type_enum?->value === SurchargeTypeEnum::Night;

        if ($hasFrom !== $hasTo || ($isNight && ! $hasFrom)) {
            throw ValidationException::withMessages([
                $hasFrom ? 'time_to' : 'time_from' => ['A time window needs both a start and an end.'],
            ])
                ->errorBag('updateWorkTimeSurchargeType');
        }
    }
}
