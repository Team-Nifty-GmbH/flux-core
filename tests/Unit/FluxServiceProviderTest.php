<?php

use Illuminate\Support\Facades\File;
use function Livewire\invade;

beforeEach(function (): void {
    // The cache files belong to this test alone. In the shared skeleton every parallel process would boot from them.
    $this->bootstrapPath = sys_get_temp_dir() . '/' . uniqid('flux-bootstrap-', true);
    File::makeDirectory($this->bootstrapPath . '/cache', recursive: true);
    $this->app->useBootstrapPath($this->bootstrapPath);
});

afterEach(function (): void {
    File::deleteDirectory($this->bootstrapPath);
});

test('boot commands filters out non-existing cached command classes', function (): void {
    // Write a cache file with one valid and one invalid command class
    file_put_contents($this->app->bootstrapPath('cache/flux-commands.php'), sprintf(
        "<?php\nreturn %s;\n",
        var_export([
            'NonExistent\\Command\\ShouldBeFiltered',
            FluxErp\Console\Commands\FluxOptimize::class,
        ], true)
    ));

    $provider = new FluxErp\FluxServiceProvider($this->app);
    invade($provider)->bootCommands();

    // The non-existing class should not be registered as a command
    $commands = array_keys(Illuminate\Support\Facades\Artisan::all());

    expect($commands)->not->toContain('NonExistent\\Command\\ShouldBeFiltered');
});
