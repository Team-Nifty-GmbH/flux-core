<?php

namespace FluxErp\Console\Commands;

use Illuminate\Console\Command;
use Spatie\LaravelSettings\SettingsContainer;

class SettingsClearCacheCommand extends Command
{
    protected $description = 'Clear the cached settings, ignoring settings classes of removed packages';

    protected $signature = 'flux:settings-clear-cache';

    public function handle(): int
    {
        // After composer removed a package, the discovered settings, the classes loaded at boot and a cached config
        // may still name its settings class, and settings:clear-cache dies on it. Forget them; optimize discovers again.
        $this->callSilently('settings:clear-discovered');
        config(['settings.settings' => array_values(array_filter(config('settings.settings', []), 'class_exists'))]);
        app(SettingsContainer::class)->clearCache();

        return $this->call('settings:clear-cache');
    }
}
