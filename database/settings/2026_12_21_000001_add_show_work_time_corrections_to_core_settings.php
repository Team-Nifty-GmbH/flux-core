<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class() extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('flux.show_work_time_corrections', false);
    }

    public function down(): void
    {
        $this->migrator->delete('flux.show_work_time_corrections');
    }
};
