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
        // An instance that has not run the settings migration yet throws on the
        // missing property, so the dashboard falls back to the old default.
        $this->params['timeFrame'] = rescue(
            fn () => app(CoreSettings::class)->dashboard_time_frame,
            TimeFrameEnum::ThisMonth,
            false
        );
    }
}
