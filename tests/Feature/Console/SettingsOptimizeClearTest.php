<?php

use FluxErp\Console\Commands\SettingsClearCacheCommand;
use Illuminate\Support\ServiceProvider;
use Spatie\LaravelSettings\SettingsContainer;

afterEach(function (): void {
    @unlink(config('settings.discovered_settings_cache_path') . '/settings.php');
    app(SettingsContainer::class)->clearCache();
});

test('optimize:clear survives settings of a removed package', function (): void {
    $removed = 'Removed\\Package\\Settings\\GoneSettings';
    $discovered = config('settings.discovered_settings_cache_path') . '/settings.php';

    // State after composer removed a package: the discovered cache, the classes loaded at boot
    // and a cached config still name a settings class that no longer exists.
    file_put_contents($discovered, '<?php return ' . var_export([$removed], true) . ';');
    config()->push('settings.settings', $removed);
    app(SettingsContainer::class)->clearCache()->getSettingClasses();

    // Registered by class, so optimize:clear runs it even when an old flux-commands.php does not list it yet.
    expect(ServiceProvider::$optimizeClearCommands['flux-settings'])->toBe(SettingsClearCacheCommand::class);

    $this->artisan('flux:settings-clear-cache')
        ->assertExitCode(0);

    expect(file_exists($discovered))->toBeFalse()
        ->and(app(SettingsContainer::class)->getSettingClasses())->not->toContain($removed);
});
