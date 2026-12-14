<?php

namespace FluxErp\Traits\Livewire\Widget;

use FluxErp\Models\WorkTime;

trait ShowsWorkedTime
{
    /**
     * The worked time of a running shift. The browser keeps counting it, so it stays right between two updates of
     * the widget; while a pause runs it stands still until the pause ends and the widget updates.
     */
    protected function workedTimeSubLabel(WorkTime $workTime): string
    {
        $workedMs = $workTime->workedTimeMs();
        $isCounting = is_null($workTime->ended_at)
            && $workTime->children->doesntContain(
                fn (WorkTime $child) => $child->is_pause && is_null($child->ended_at)
            );
        $minutes = intdiv($workedMs, 60000);

        return '<span x-data="{
                timer: null,
                init() {
                    if (! ' . ($isCounting ? 'true' : 'false') . ') return;
                    const startedAt = Date.now() - ' . $workedMs . ';
                    this.timer = setInterval(() => {
                        const minutes = Math.floor((Date.now() - startedAt) / 60000);
                        this.$el.textContent = this.$el.dataset.template.replace(
                            \':time\',
                            Math.floor(minutes / 60) + \':\' + String(minutes % 60).padStart(2, \'0\')
                        );
                    }, 10000);
                },
                destroy() { clearInterval(this.timer); },
            }" data-template="' . e(__(':time h worked')) . '">'
            . e(__(':time h worked', ['time' => sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60)]))
            . '</span>';
    }
}
