<?php

namespace FluxErp\Actions\WorkTime;

use Carbon\Carbon;
use FluxErp\Actions\FluxAction;
use FluxErp\Models\WorkTime;
use FluxErp\Rulesets\WorkTime\UpdateWorkTimeRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class UpdateWorkTime extends FluxAction
{
    public static function models(): array
    {
        return [WorkTime::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateWorkTimeRuleset::class;
    }

    public function performAction(): Model
    {
        $workTime = resolve_static(WorkTime::class, 'query')
            ->whereKey($this->data['id'])
            ->first();

        if (! $workTime->is_daily_work_time
            && $workTime->ended_at
            && array_key_exists('ended_at', $this->data)
            && Carbon::parse($this->data['ended_at'])->notEqualTo($workTime->ended_at)
        ) {
            $endedAt = match (true) {
                is_null($this->data['ended_at']) => $workTime->ended_at,
                default => Carbon::parse($this->data['ended_at'])
            };

            if ($endedAt->lt($workTime->ended_at)) {
                $this->data['paused_time_ms'] = bcsub(
                    $workTime->paused_time_ms,
                    $endedAt->diffInMilliseconds($workTime->ended_at)
                );
            } else {
                $this->data['paused_time_ms'] = bcadd(
                    $workTime->paused_time_ms,
                    $workTime->ended_at->diffInMilliseconds(now())
                );
            }
        }

        if (is_null(data_get($this->data, 'is_billable')) && array_key_exists('is_billable', $this->data)) {
            unset($this->data['is_billable']);
        }

        $workTime->fill($this->data);

        if ($workTime->is_daily_work_time && $workTime->is_locked && ! $workTime->is_pause) {
            // if a daily work time pause is currently running delete it
            $pauseTime = resolve_static(WorkTime::class, 'query')
                ->when(
                    $workTime->user_id,
                    fn (Builder $query) => $query->where('user_id', $workTime->user_id),
                    fn (Builder $query) => $query->where('employee_id', $workTime->employee_id)
                )
                ->where('is_daily_work_time', true)
                ->where('is_locked', false)
                ->where('is_pause', true)
                ->whereNull('ended_at')
                ->latest()
                ->first();

            if (! is_null($pauseTime)) {
                $workTime->ended_at = $pauseTime->started_at;
                $pauseTime->delete();
            }

            // end all active work times for this user
            resolve_static(WorkTime::class, 'query')
                ->when(
                    $workTime->user_id,
                    fn (Builder $query) => $query->where('user_id', $workTime->user_id),
                    fn (Builder $query) => $query->where('employee_id', $workTime->employee_id)
                )
                ->where('is_locked', false)
                ->where('id', '!=', $workTime->id)
                ->get()
                ->each(function (WorkTime $workTime): void {
                    if ($workTime->is_daily_work_time && ! $workTime->is_pause) {
                        // Another open work day is closed here, the action would cascade back
                        $workTime->ended_at ??= now();
                        $workTime->is_locked = true;
                        $workTime->save();

                        return;
                    }

                    $workTime->ended_at ??= now()->toDateTimeString();
                    $workTime->is_locked = true;
                    UpdateWorkTime::make($workTime->toArray())->execute();
                });
        }

        if ($workTime->is_locked) {
            $workTime->total_time_ms =
                bcsub(
                    $workTime->started_at->diffInMilliseconds($workTime->ended_at),
                    $workTime->paused_time_ms ?? 0,
                    0
                );

            if ($workTime->is_pause) {
                $workTime->total_time_ms = bcmul($workTime->total_time_ms, -1, 0);
            }
        }

        $workTime->save();

        return $workTime->withoutRelations()->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $workTime = resolve_static(WorkTime::class, 'query')
            ->whereKey($this->data['id'])
            ->first();

        if ($workTime->user_id !== auth()->user()?->getKey()
            && ! resolve_static(UpdateLockedWorkTime::class, 'canPerformAction', [false])
        ) {
            throw ValidationException::withMessages([
                'id' => ['Only own work times can be changed.'],
            ])
                ->errorBag('updateWorkTime');
        }

        if ($this->getData('ended_at')
            && $workTime->started_at->gt(Carbon::parse($this->getData('ended_at')))
        ) {
            throw ValidationException::withMessages([
                'ended_at' => [__('The ended_at must be a date after :date.', ['date' => $workTime->started_at])],
            ])
                ->errorBag('updateWorkTime');
        }

        // attendance ends when it is stamped, a later end is a locked work time.
        // Clients send their own clock, an end up to two minutes ahead counts as now.
        if ($workTime->is_daily_work_time
            && ! $workTime->is_pause
            && $this->getData('ended_at')
            && Carbon::parse($this->getData('ended_at'))->isFuture()
            && ! resolve_static(UpdateLockedWorkTime::class, 'canPerformAction', [false])
        ) {
            if (Carbon::parse($this->getData('ended_at'))->gt(now()->addMinutes(2))) {
                throw ValidationException::withMessages([
                    'ended_at' => ['The end must not be in the future.'],
                ])
                    ->errorBag('updateWorkTime');
            }

            $this->data['ended_at'] = now()->toDateTimeString();
        }
    }
}
