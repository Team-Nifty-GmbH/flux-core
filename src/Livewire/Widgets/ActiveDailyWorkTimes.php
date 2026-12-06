<?php

namespace FluxErp\Livewire\Widgets;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Support\Widgets\ValueList;
use FluxErp\Models\WorkTime;

class ActiveDailyWorkTimes extends ValueList
{
    public static function getCategory(): ?string
    {
        return 'Time Tracking';
    }

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function calculateList(): void
    {
        $workTimes = resolve_static(WorkTime::class, 'query')
            ->where('is_daily_work_time', true)
            ->where('is_locked', false)
            ->where('is_pause', false)
            ->with([
                'user:id,name',
                'children' => fn ($query) => $query->where('is_pause', true),
            ])
            ->get();

        $usersWithPause = resolve_static(WorkTime::class, 'query')
            ->where('is_daily_work_time', true)
            ->where('is_locked', false)
            ->where('is_pause', true)
            ->whereIn('user_id', $workTimes->pluck('user_id'))
            ->pluck('user_id')
            ->flip();

        $this->items = $workTimes->map(fn (WorkTime $item) => [
            'id' => $item->id,
            'label' => '<div class="flex gap-1.5 items-center">' .
                    (
                        $usersWithPause->has($item->user_id)
                        ? '<span class="relative flex h-3 w-3">
                              <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-amber-400 opacity-75"></span>
                              <span class="relative inline-flex rounded-full h-3 w-3 bg-amber-500"></span>
                           </span>'
                        : '<span class="relative flex h-3 w-3">
                              <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                              <span class="relative inline-flex rounded-full h-3 w-3 bg-emerald-500"></span>
                           </span>'
                    )
                    . '<div>' . $item->user?->name . '</div>
                </div>',
            'subLabel' => __(':time h worked', [
                'time' => sprintf('%d:%02d', intdiv($minutes = intdiv($item->workedTimeMs(), 60000), 60), $minutes % 60),
            ]),
            'value' => $item->started_at
                ->locale(app()->getLocale())
                ->timezone(auth()->user()?->timezone ?? config('app.timezone'))
                ->isoFormat('L LT'),
            'growthRate' => null,
        ])->toArray();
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
