<?php

namespace FluxErp\Livewire\Dashboard;

use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Livewire\Support\Dashboard as BaseDashboard;
use FluxErp\Settings\CoreSettings;
use FluxErp\Traits\Livewire\Dashboard\SupportsGrouping;

class Dashboard extends BaseDashboard
{
    use SupportsGrouping;

    public function mount(): void
    {
        $this->params['timeFrame'] = rescue(
            fn (): string => app(CoreSettings::class)->dashboard_time_frame,
            TimeFrameEnum::ThisMonth,
            false
        );
    }
}
