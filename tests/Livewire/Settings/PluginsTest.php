<?php

use FluxErp\Livewire\Settings\Plugins;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Plugins::class)
        ->assertOk();
});

test('renders installed plugins when available plugins cannot be fetched', function (): void {
    $process = new Symfony\Component\Process\Process(['php', '-r', 'exit(1);']);
    $process->run();

    $composer = Mockery::mock(FluxErp\Helpers\Composer::class);
    $composer->shouldReceive('showAvailable')
        ->andThrow(new Symfony\Component\Process\Exception\ProcessFailedException($process));
    $composer->shouldReceive('installed')
        ->andReturn(['installed' => ['team-nifty-gmbh/flux-erp' => ['name' => 'team-nifty-gmbh/flux-erp']]]);
    app()->instance('composer', $composer);
    Illuminate\Support\Facades\Cache::forget('flux.plugins.available');

    Livewire::withoutLazyLoading()
        ->test(Plugins::class)
        ->assertOk()
        ->assertSet('installed', fn (array $installed): bool => array_key_exists('team-nifty-gmbh/flux-erp', $installed));
});

test('installing uploaded plugins only takes files uploaded through the form', function (): void {
    $upload = new class() extends FluxErp\Actions\Plugins\Upload
    {
        public static array $received = [];

        public function performAction(): true
        {
            self::$received[] = $this->data['packages'][0]->getClientOriginalName();

            return true;
        }
    };
    app()->bind(FluxErp\Actions\Plugins\Upload::class, $upload::class);

    $composer = Mockery::mock(FluxErp\Helpers\Composer::class);
    $composer->shouldReceive('showAvailable')->andReturn([]);
    $composer->shouldReceive('installed')
        ->andReturn(['installed' => ['team-nifty-gmbh/flux-erp' => ['name' => 'team-nifty-gmbh/flux-erp']]]);
    app()->instance('composer', $composer);
    Illuminate\Support\Facades\Cache::forget('flux.plugins.available');

    $zipPath = tempnam(sys_get_temp_dir(), 'flux-plugin-');
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::OVERWRITE);
    $zip->addFromString('composer.json', '{}');
    $zip->close();
    $zipContent = file_get_contents($zipPath);
    unlink($zipPath);

    Livewire::withoutLazyLoading()
        ->test(Plugins::class)
        ->set('file.file', [
            Illuminate\Http\UploadedFile::fake()->createWithContent('first.zip', $zipContent),
            Illuminate\Http\UploadedFile::fake()->createWithContent('second.zip', $zipContent),
        ])
        ->set('file.stagedFiles.1.upload', 'invalid:' . 'second.zip')
        ->call('installUploaded');

    expect($upload::$received)->toBe(['first.zip']);
});

test('renders when composer reports no installed packages', function (): void {
    $composer = Mockery::mock(FluxErp\Helpers\Composer::class);
    $composer->shouldReceive('showAvailable')->andReturn([]);
    $composer->shouldReceive('installed')->andReturn(['installed' => []]);
    app()->instance('composer', $composer);
    Illuminate\Support\Facades\Cache::forget('flux.plugins.available');

    Livewire::withoutLazyLoading()
        ->test(Plugins::class)
        ->assertOk()
        ->assertSet('installed', []);
});

test('readme is converted without raw html and script links', function (): void {
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flux-plugin-readme-' . Illuminate\Support\Str::uuid();
    mkdir($path);
    file_put_contents(
        $path . DIRECTORY_SEPARATOR . 'README.md',
        "# Example\n\n<b onclick=\"run()\">bold</b>\n\n[link](javascript:run())\n"
    );

    $composer = Mockery::mock(FluxErp\Helpers\Composer::class);
    $composer->shouldReceive('showAvailable')->andReturn([]);
    $composer->shouldReceive('installed')->andReturn(['installed' => []]);
    $composer->shouldReceive('show')->with('example/package')->andReturn(['path' => $path]);
    app()->instance('composer', $composer);
    Illuminate\Support\Facades\Cache::forget('flux.plugins.available');

    $readme = Livewire::withoutLazyLoading()
        ->test(Plugins::class)
        ->call('more', 'example/package')
        ->get('readme');

    unlink($path . DIRECTORY_SEPARATOR . 'README.md');
    rmdir($path);

    expect($readme)
        ->toContain('<h1>Example</h1>')
        ->not->toContain('onclick')
        ->not->toContain('javascript:');
});

test('changelog is converted without raw html and script links', function (): void {
    Illuminate\Support\Facades\Http::fake([
        'api.github.com/*' => Illuminate\Support\Facades\Http::response([
            'body' => "## Changes\n\n<b onclick=\"run()\">bold</b>\n\n[link](javascript:run())\n",
        ]),
    ]);

    $composer = Mockery::mock(FluxErp\Helpers\Composer::class);
    $composer->shouldReceive('showAvailable')->andReturn([]);
    $composer->shouldReceive('installed')->andReturn(['installed' => []]);
    app()->instance('composer', $composer);
    Illuminate\Support\Facades\Cache::forget('flux.plugins.available');

    $readme = Livewire::withoutLazyLoading()
        ->test(Plugins::class)
        ->set('installed', ['example/package' => ['source' => 'https://github.com/example/package']])
        ->call('showChangeLog', 'example/package', '1.0.0')
        ->get('update.readme');

    expect($readme)
        ->toContain('<h2>Changes</h2>')
        ->not->toContain('onclick')
        ->not->toContain('javascript:');
});
