<?php

namespace FluxErp\Actions\WorkTimeModel;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\WorkTimeModel;
use FluxErp\Rulesets\WorkTimeModel\CreateWorkTimeModelRuleset;
use Illuminate\Validation\ValidationException;

class CreateWorkTimeModel extends FluxAction
{
    public static function models(): array
    {
        return [WorkTimeModel::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateWorkTimeModelRuleset::class;
    }

    public function performAction(): WorkTimeModel
    {
        $workTimeModel = app(WorkTimeModel::class, ['attributes' => $this->getData()]);
        $workTimeModel->save();

        return $workTimeModel->refresh();
    }

    protected function prepareForValidation(): void
    {
        if (data_get($this->data, 'has_fixed_hours') === false) {
            $this->data = array_merge($this->data, [
                'weekly_hours' => 0,
                'cycle_weeks' => 1,
                'work_days_per_week' => null,
                'max_overtime_hours' => null,
            ]);
        }
    }

    protected function validateData(): void
    {
        parent::validateData();

        $errors = [];
        foreach ($this->getData('break_rules') ?? [] as $index => $breakRule) {
            // A break of 100 percent or more would leave no work time
            if (data_get($breakRule, 'is_percentage') && bccomp(data_get($breakRule, 'value'), 100) !== -1) {
                $errors['break_rules.' . $index . '.value'] = [
                    __('validation.lt.numeric', ['attribute' => __('Break in percent'), 'value' => 100]),
                ];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)->errorBag('createWorkTimeModel');
        }
    }
}
