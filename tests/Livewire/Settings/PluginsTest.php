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
