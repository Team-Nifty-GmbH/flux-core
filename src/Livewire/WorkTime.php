<?php

namespace FluxErp\Livewire;

use FluxErp\Livewire\Forms\WorkTimeForm;
use FluxErp\Models\User;
use FluxErp\Models\WorkTime as WorkTimeModel;
use FluxErp\Models\WorkTimeType;
use FluxErp\Traits\Livewire\Actions;
use FluxErp\Traits\Model\Trackable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Application;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Throwable;

class WorkTime extends Component
{
    use Actions;

    public array $activeWorkTimes = [];

    public WorkTimeForm $dailyWorkTime;

    public WorkTimeForm $dailyWorkTimePause;

    public WorkTimeForm $workTime;

    public function mount(): void
    {
        $this->loadWorkTimes();
    }

    public function render(): Factory|Application|View
    {
        return view('flux::livewire.work-time', [
            'workTimeTypes' => resolve_static(WorkTimeType::class, 'query')
                ->select(['id', 'name', 'is_billable'])
                ->get()
                ->toArray(),
            'trackableTypes' => get_models_with_trait(Trackable::class),
        ]);
    }

    public function loadWorkTimes(): void
    {
        $this->activeWorkTimes = resolve_static(WorkTimeModel::class, 'query')
            ->with('workTimeType:id,name')
            ->where('user_id', auth()->id())
            ->where('is_daily_work_time', false)
            ->where('is_locked', false)
            ->get()
            ->toArray();

        $this->dailyWorkTime->reset();
        $this->dailyWorkTime->fill(resolve_static(WorkTimeModel::class, 'query')
            ->where('user_id', auth()->id())
            ->where('is_daily_work_time', true)
            ->where('is_pause', false)
            ->where('is_locked', false)
            ->whereNull('ended_at')
            ->first() ?? []);

        $this->dailyWorkTimePause->reset();
        $this->dailyWorkTimePause->fill(resolve_static(WorkTimeModel::class, 'query')
            ->where('user_id', auth()->id())
            ->where('is_daily_work_time', true)
            ->where('is_pause', true)
            ->where('is_locked', false)
            ->whereNull('ended_at')
            ->first() ?? []);
    }

    #[Renderless]
    public function continue(WorkTimeModel $workTime): bool
    {
        abort_unless($workTime->user_id === auth()->id(), 403);

        $this->workTime->fill($workTime);
        $this->workTime->ended_at = null;

        if ($this->save()) {
            $this->activeWorkTimes = Arr::keyBy($this->activeWorkTimes, 'id');
            $this->activeWorkTimes[$workTime->id] = $this->workTime->toArray();
            $this->activeWorkTimes = array_values($this->activeWorkTimes);
            $this->workTime->reset();

            return true;
        }

        return false;
    }

    #[Renderless]
    public function edit(WorkTimeModel $workTime): void
    {
        abort_unless($workTime->user_id === auth()->id(), 403);

        $this->workTime->reset();
        $this->workTime->fill($workTime);

        $this->js(<<<'JS'
            $tsui.open.modal('work-time-modal');
        JS);
    }

    #[Renderless]
    public function pause(WorkTimeModel $workTime): bool
    {
        abort_unless($workTime->user_id === auth()->id(), 403);

        $this->workTime->fill($workTime);
        $this->workTime->ended_at = now()->toDateTimeString();

        if ($this->save()) {
            $this->activeWorkTimes = Arr::keyBy($this->activeWorkTimes, 'id');
            $this->activeWorkTimes[$workTime->id] = $this->workTime->toArray();
            $this->activeWorkTimes = array_values($this->activeWorkTimes);
            $this->workTime->reset();

            return true;
        }

        return false;
    }

    #[Renderless]
    public function recordSelected(array $data): void
    {
        $this->workTime->name = data_get($data, 'label') ?? data_get($data, 'name');
        $this->workTime->description = data_get($data, 'description');
        $this->workTime->contact_id = data_get($data, 'contact_id');

        if (
            is_null($this->workTime->contact_id)
            && method_exists($modelClass = morphed_model($this->workTime->trackable_type), 'getContactId')
        ) {
            $this->workTime->contact_id = resolve_static($modelClass, 'query')
                ->whereKey($this->workTime->trackable_id)
                ->first()
                ->getContactId();
        }
    }

    #[Renderless]
    public function resetWorkTime(): void
    {
        $this->workTime->reset();
    }

    #[Renderless]
    public function save(): bool
    {
        $isNew = is_null($this->workTime->id);

        try {
            if (! $this->workTime->is_daily_work_time) {
                $this->workTime->parent_id = $this->dailyWorkTime->id;
            }

            $this->workTime->save();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->workTime);

            return false;
        }

        if ($isNew) {
            $this->activeWorkTimes[] = $this->workTime->toArray();
            $this->workTime->reset();
        } else {
            $this->activeWorkTimes = Arr::keyBy($this->activeWorkTimes, 'id');
            $this->activeWorkTimes[$this->workTime->id] = $this->workTime->toArray();
            $this->activeWorkTimes = array_values($this->activeWorkTimes);
        }

        return true;
    }

    #[Renderless]
    public function start(?array $data = null): void
    {
        if ($trackableType = data_get($data, 'trackable_type')) {
            $model = morph_to($trackableType, data_get($data, 'trackable_id'));

            if ($model) {
                $data['trackable_type'] = $model->getMorphClass();
                try {
                    $data['contact_id'] ??= $model->getContactId();
                } catch (Throwable) {
                }
            } else {
                $data['trackable_type'] = morph_alias(morphed_model($trackableType) ?? $trackableType);
            }
        }

        $this->workTime->fill(Arr::only($data ?? [], [
            'contact_id',
            'work_time_type_id',
            'trackable_type',
            'trackable_id',
            'name',
            'description',
            'is_billable',
        ]));

        $this->js(<<<'JS'
            $tsui.open.modal('work-time-modal');
        JS);
    }

    #[Renderless]
    public function stop(WorkTimeModel $workTime): bool
    {
        abort_unless($workTime->user_id === auth()->id(), 403);

        $this->workTime->fill($workTime);
        $this->workTime->ended_at = now()->toDateTimeString();
        $this->workTime->is_locked = true;

        if ($save = $this->save()) {
            $this->activeWorkTimes = Arr::keyBy($this->activeWorkTimes, 'id');
            unset($this->activeWorkTimes[$workTime->id]);
            $this->activeWorkTimes = array_values($this->activeWorkTimes);
            $this->workTime->reset();
        }

        return $save;
    }

    #[Renderless]
    public function togglePauseWorkDay(bool $start): void
    {
        if ($start) {
            $this->dailyWorkTimePause->fill([
                'user_id' => auth()->id(),
                'parent_id' => $this->dailyWorkTime->id,
                'started_at' => now()->toDateTimeString(),
                'is_daily_work_time' => true,
                'is_pause' => true,
            ]);
        } else {
            $this->dailyWorkTimePause->ended_at = now()->toDateTimeString();
            $this->dailyWorkTimePause->is_locked = true;
        }

        try {
            $this->dailyWorkTimePause->save();
        } catch (ValidationException $e) {
            exception_to_notifications($e, $this);
            $this->loadWorkTimes();

            return;
        }

        if (! $start) {
            $this->dailyWorkTimePause->reset();
        }
    }

    #[Renderless]
    public function toggleWorkDay(bool $start): void
    {
        if ($start) {
            $this->dailyWorkTime->fill([
                'user_id' => auth()->id(),
                'started_at' => now()->toDateTimeString(),
                'is_daily_work_time' => true,
                'is_pause' => false,
            ]);
        } else {
            $this->dailyWorkTime->ended_at = now()->toDateTimeString();
            $this->dailyWorkTime->is_locked = true;

            $this->reset('activeWorkTimes');
            $this->dailyWorkTimePause->reset();
        }

        try {
            $this->dailyWorkTime->save();
        } catch (ValidationException $e) {
            exception_to_notifications($e, $this, form: $this->dailyWorkTime);
        }

        if (! $start) {
            $this->dailyWorkTime->reset();
        }
    }

    protected function getListeners(): array
    {
        $listeners = [
            'echo-private:' . resolve_static(WorkTimeType::class, 'getBroadcastChannel')
            . ',.WorkTimeTypeCreated' => '$refresh',
        ];

        if ($userId = auth()->id()) {
            $userChannel = 'echo-private:' . morph_alias(User::class) . '.' . $userId;
            $listeners[$userChannel . ',.WorkTimeCreated'] = 'loadWorkTimes';
            $listeners[$userChannel . ',.WorkTimeUpdated'] = 'loadWorkTimes';
            $listeners[$userChannel . ',.WorkTimeDeleted'] = 'loadWorkTimes';
        }

        return $listeners;
    }
}
