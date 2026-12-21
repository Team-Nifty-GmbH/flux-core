<?php

namespace FluxErp\Actions\WorkTimeModel;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\WorkTimeModel;
use FluxErp\Rulesets\WorkTimeModel\UpdateWorkTimeModelRuleset;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class UpdateWorkTimeModel extends FluxAction
{
    public static function models(): array
    {
        return [WorkTimeModel::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateWorkTimeModelRuleset::class;
    }

    public function performAction(): WorkTimeModel
    {
        $workTimeModel = resolve_static(WorkTimeModel::class, 'query')
            ->whereKey($this->getData('id'))
            ->firstOrFail();

        $data = $this->getData();
        $schedules = Arr::pull($data, 'schedules');

        $workTimeModel->fill($data);
        $workTimeModel->save();

        if (is_array($schedules)) {
            $workTimeModel->schedules()->delete();

            foreach ($schedules as $week) {
                foreach (data_get($week, 'days') ?? [] as $day) {
                    if (bccomp(data_get($day, 'work_hours'), 0) === 0) {
                        continue;
                    }

                    $workTimeModel->schedules()->create(
                        array_merge(
                            $day,
                            [
                                'week_number' => data_get($week, 'week_number') ?? 1,
                                'break_minutes' => data_get($day, 'break_minutes') ?? 0,
                            ]
                        )
                    );
                }
            }
        }

        return $workTimeModel->fresh('schedules');
    }

    protected function prepareForValidation(): void
    {
        if (data_get($this->data, 'has_fixed_hours') === false) {
            $this->data = array_merge($this->data, [
                'weekly_hours' => 0,
                'cycle_weeks' => 1,
                'max_overtime_hours' => null,
            ]);
        }
    }

    protected function validateData(): void
    {
        parent::validateData();

        $workTimeModel = resolve_static(WorkTimeModel::class, 'query')
            ->whereKey($this->getData('id'))
            ->first(['id', 'work_days_per_week', 'has_flexible_work_days'])
            ->fill(Arr::only($this->getData(), ['work_days_per_week', 'has_flexible_work_days']));

        if ($workTimeModel->has_flexible_work_days && ! $workTimeModel->work_days_per_week) {
            throw ValidationException::withMessages([
                'work_days_per_week' => [
                    __('validation.required', ['attribute' => __('Work Days Per Week')]),
                ],
            ])
                ->errorBag('updateWorkTimeModel');
        }
    }
}
