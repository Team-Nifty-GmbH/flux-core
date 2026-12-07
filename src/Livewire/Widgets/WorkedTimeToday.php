<?php

namespace FluxErp\Livewire\Widgets;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Models\WorkTime;
use FluxErp\Traits\Livewire\Widget\Widgetable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Renderless;
use Livewire\Component;

class WorkedTimeToday extends Component
{
    use Widgetable;

    public bool $isCounting = false;

    public bool $isPaused = false;

    public ?string $startedAt = null;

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

        $workDays = resolve_static(WorkTime::class, 'query')
            ->where('user_id', auth()->id())
            ->where('is_daily_work_time', true)
            ->where('is_pause', false)
            ->where(fn (Builder $query) => $query
                ->where('is_locked', false)
                ->orWhere(
                    'started_at',
                    '>=',
                    now($timezone)->startOfDay()->setTimezone(config('app.timezone'))
                )
            )
            ->with(['children' => fn ($query) => $query->where('is_pause', true)])
            ->orderBy('started_at')
            ->get();

        $running = $workDays->firstWhere('is_locked', false);

        $this->workedMs = $workDays->sum(fn (WorkTime $workDay): int => $workDay->workedTimeMs());
        $this->isPaused = (bool) $running?->children->contains(
            fn (WorkTime $pause): bool => is_null($pause->ended_at)
        );
        $this->isCounting = $running && ! $this->isPaused;
        $this->startedAt = $workDays->first()?->started_at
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
            $this->modelChannel(WorkTime::class) => [
                WorkTime::class => ['dailyUpdated', 'deleted'],
            ],
        ];
    }
}
