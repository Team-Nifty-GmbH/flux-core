<?php

namespace FluxErp\Actions\WorkTime;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\WorkTime;
use FluxErp\Rulesets\WorkTime\DeleteWorkTimeRuleset;
use Illuminate\Validation\ValidationException;

class DeleteWorkTime extends FluxAction
{
    public static function models(): array
    {
        return [WorkTime::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteWorkTimeRuleset::class;
    }

    public function performAction(): ?bool
    {
        $workTime = resolve_static(WorkTime::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        $workTime->children()
            ->where('is_pause', true)
            ->get()
            ->each(fn (WorkTime $pause) => $pause->delete());

        $workTime->children()
            ->where('is_pause', false)
            ->update(['parent_id' => null]);

        return $workTime->delete();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (resolve_static(WorkTime::class, 'query')
            ->whereKey($this->data['id'])
            ->whereNotNull('order_position_id')
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'order_position' => ['The given work time has an order position'],
            ])->errorBag('deleteWorkTime');
        }
    }
}
