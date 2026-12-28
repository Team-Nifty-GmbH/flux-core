<?php

namespace FluxErp\Actions\WorkTime;

use Carbon\Carbon;
use FluxErp\Actions\FluxAction;
use FluxErp\Models\WorkTime;
use FluxErp\Rulesets\WorkTime\CreateWorkTimeRuleset;
use Illuminate\Validation\ValidationException;

class CreateWorkTime extends FluxAction
{
    public static function models(): array
    {
        return [WorkTime::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateWorkTimeRuleset::class;
    }

    public function performAction(): WorkTime
    {
        $workTime = app(WorkTime::class, ['attributes' => $this->data]);

        if (is_null(data_get($this->data, 'is_billable'))) {
            $workTime->is_billable = $workTime->workTimeType?->is_billable ?? false;
        }

        $workTime->save();

        return $workTime->refresh();
    }

    protected function isAttendance(): bool
    {
        return $this->getData('is_daily_work_time') && ! $this->getData('is_pause');
    }

    protected function prepareForValidation(): void
    {
        $this->data['user_id'] = auth()->user()->id;
    }

    protected function validateData(): void
    {
        parent::validateData();

        // attendance is stamped while it happens, booking it afterwards is a locked work time.
        // Clients send their own clock, a start up to two minutes ago counts as now.
        if ($this->isAttendance() && ! resolve_static(CreateLockedWorkTime::class, 'canPerformAction', [false])) {
            $errors = [];

            if ($this->getData('started_at')
                && Carbon::parse($this->getData('started_at'))->lt(now()->subMinutes(2))
            ) {
                $errors['started_at'] = ['The start must not be in the past.'];
            }

            if ($this->getData('ended_at')) {
                $errors['ended_at'] = ['A running work day can not have an end.'];
            }

            if ($this->getData('is_locked')) {
                $errors['is_locked'] = ['A running work day can not be locked.'];
            }

            if ($errors) {
                throw ValidationException::withMessages($errors)
                    ->errorBag('createWorkTime');
            }
        }

        if ($this->isAttendance()
            && ! $this->getData('ended_at')
            && resolve_static(WorkTime::class, 'query')
                ->where('user_id', $this->getData('user_id'))
                ->where('is_daily_work_time', true)
                ->where('is_locked', false)
                ->where('is_pause', false)
                ->whereNull('ended_at')
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'is_daily_work_time' => ['A work day is already running.'],
            ])
                ->errorBag('createWorkTime');
        }

        if (! $this->getData('is_pause')
            || ! $this->getData('is_daily_work_time')
            || $this->getData('ended_at')
        ) {
            return;
        }

        $hasOpenPause = resolve_static(WorkTime::class, 'query')
            ->where('user_id', $this->getData('user_id'))
            ->where('is_daily_work_time', true)
            ->where('is_locked', false)
            ->where('is_pause', true)
            ->whereNull('ended_at')
            ->exists();

        if ($hasOpenPause) {
            throw ValidationException::withMessages([
                'is_pause' => ['A pause is already running.'],
            ])
                ->errorBag('createWorkTime');
        }
    }
}
