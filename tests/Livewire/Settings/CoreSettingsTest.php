<?php

use FluxErp\Livewire\Settings\CoreSettings;
use FluxErp\Models\Employee;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Models\Product;
use FluxErp\Settings\CoreSettings as CoreSettingsData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function switchMediaMove(bool $isOn): void
{
    $settings = app(CoreSettingsData::class);
    $settings->move_media_to_private_disk = $isOn;
    $settings->save();
}

function publicFile(Model $model, string $collection = 'default'): Media
{
    return $model->addMedia(UploadedFile::fake()->create('document.txt', 1))
        ->toMediaCollection($collection, 'public');
}

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config(['media-library.disk_name' => 'public']);
});

test('renders successfully', function (): void {
    Livewire::test(CoreSettings::class)
        ->assertOk();
});

test('shows how many files are left to move until moving is switched on', function (): void {
    switchMediaMove(false);
    $folder = app(MediaFolder::class)->create(['name' => 'private']);
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2025-01-01',
    ]);
    $employee->mediaFolders()->attach($folder->getKey());
    publicFile($employee);
    publicFile($employee);
    publicFile($folder);
    // none of these has to move
    publicFile(app(MediaFolder::class)->create(['name' => 'shared']));
    publicFile(Product::factory()->create());
    $employee->addMedia(UploadedFile::fake()->create('new.txt', 1))->toMediaCollection('default');

    Livewire::test(CoreSettings::class)
        ->assertViewHas('mediaAwaitingMove', 3)
        ->assertSee('3 existing files are not in the private storage yet.');

    switchMediaMove(true);

    Livewire::test(CoreSettings::class)
        ->assertDontSee('existing files are not in the private storage yet.');
});

test('shows no hint when nothing is left to move', function (): void {
    switchMediaMove(false);

    Livewire::test(CoreSettings::class)
        ->assertDontSee('existing files are not in the private storage yet.');
});
