<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class() extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('flux.dashboard_time_frame', 'This Month');
    }

    public function down(): void
    {
        $this->migrator->delete('flux.dashboard_time_frame');
    }
};
