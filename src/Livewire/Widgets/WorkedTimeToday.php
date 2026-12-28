<?php

namespace FluxErp\Livewire\Widgets;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Models\User;
use FluxErp\Models\WorkTime;
use FluxErp\Traits\Livewire\Widget\Widgetable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;

class WorkedTimeToday extends Component
{
    use Widgetable;

    #[Locked]
    public ?string $endedAt = null;

    #[Locked]
    public bool $isCounting = false;

    #[Locked]
    public bool $isPaused = false;

    #[Locked]
    public int $loadedAt = 0;

    #[Locked]
    public ?string $startedAt = null;

    #[Locked]
    public int $workedMs = 0;

    public static function getCategory(): ?string
    {
        return 'Time Tracking';
    }

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function mount(): void
    {
        $this->loadData();
    }

    public function render(): View
    {
        return view('flux::livewire.widgets.worked-time-today');
    }

    #[Renderless]
    public function loadData(): void
    {
        $timezone = auth()->user()?->timezone ?? config('app.timezone');
        $startOfToday = now($timezone)->startOfDay()->setTimezone(config('app.timezone'));

        $workDays = resolve_static(WorkTime::class, 'query')
            ->where('user_id', auth()->id())
            ->where('is_daily_work_time', true)
            ->where('is_pause', false)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->where('is_locked', false)
                    ->whereNull('ended_at')
                )
                ->orWhereBetween('ended_at', [$startOfToday, now()])
            )
            ->with(['children' => fn ($query) => $query->where('is_pause', true)])
            ->orderBy('started_at')
            ->get();

        $running = $workDays->first(
            fn (WorkTime $workDay): bool => ! $workDay->is_locked && is_null($workDay->ended_at)
        );

        $this->workedMs = $workDays->sum(fn (WorkTime $workDay): int => $workDay->workedTimeMs());
        $this->isPaused = (bool) $running?->children->contains(
            fn (WorkTime $pause): bool => is_null($pause->ended_at)
        );
        $this->isCounting = $running && is_null($running->ended_at) && ! $this->isPaused;
        $this->loadedAt = now()->getTimestampMs();
        $this->startedAt = $workDays->first()?->started_at
            ->locale(app()->getLocale())
            ->timezone($timezone)
            ->isoFormat('LT');
        $this->endedAt = $running
            ? null
            : $workDays->last()?->ended_at
                ->locale(app()->getLocale())
                ->timezone($timezone)
                ->isoFormat('LT');
    }

    protected function isDateDependent(): bool
    {
        return true;
    }

    protected function liveUpdates(): array
    {
        return [
            $this->modelChannel(User::class, auth()->id()) => [
                WorkTime::class => ['dailyUpdated', 'deleted'],
            ],
        ];
    }
}
