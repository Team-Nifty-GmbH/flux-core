<?php

use FluxErp\Enums\TimeFrameEnum;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class() extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('flux.dashboard_time_frame', TimeFrameEnum::ThisMonth);
    }

    public function down(): void
    {
        $this->migrator->delete('flux.dashboard_time_frame');
    }
};
