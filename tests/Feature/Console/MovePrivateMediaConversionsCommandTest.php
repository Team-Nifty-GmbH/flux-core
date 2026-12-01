<?php

use FluxErp\Models\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function mediaWithPublicConversion(object $model, string $disk): Media
{
    $media = $model->addMedia(UploadedFile::fake()->image(Str::random() . '.png', 800, 600))
        ->toMediaCollection(diskName: $disk);

    Storage::disk($disk)->deleteDirectory(dirname($media->getPathRelativeToRoot('thumb')));
    $media->conversions_disk = 'public';
    $media->generated_conversions = ['thumb' => true];
    $media->saveQuietly();

    Storage::disk('public')->put($media->getPathRelativeToRoot('thumb'), 'thumb-bytes');

    return $media;
}

test('dry run reports private media with public conversions and changes nothing', function (): void {
    $media = mediaWithPublicConversion($this->user, 'local');

    $this->artisan('flux:move-private-media-conversions', ['--dry-run' => true])
        ->expectsOutputToContain('Media that would move: 1')
        ->assertSuccessful();

    expect($media->refresh()->conversions_disk)->toBe('public')
        ->and(Storage::disk('public')->exists($media->getPathRelativeToRoot('thumb')))->toBeTrue()
        ->and(Storage::disk('local')->exists($media->getPathRelativeToRoot('thumb')))->toBeFalse();
});

test('moves conversions of private media to the disk of the original', function (): void {
    $media = mediaWithPublicConversion($this->user, 'local');
    $path = $media->getPathRelativeToRoot('thumb');

    $this->artisan('flux:move-private-media-conversions')
        ->expectsOutputToContain('Media moved: 1')
        ->assertSuccessful();

    expect($media->refresh()->conversions_disk)->toBe('local')
        ->and(Storage::disk('public')->exists($path))->toBeFalse()
        ->and(Storage::disk('local')->get($path))->toBe('thumb-bytes')
        ->and($media->getUrl('thumb'))->toContain('/media-private/');
});

test('leaves conversions of public media untouched', function (): void {
    $media = mediaWithPublicConversion($this->user, 'public');
    $path = $media->getPathRelativeToRoot('thumb');

    $this->artisan('flux:move-private-media-conversions')
        ->expectsOutputToContain('Media moved: 0')
        ->assertSuccessful();

    expect($media->refresh()->conversions_disk)->toBe('public')
        ->and(Storage::disk('public')->get($path))->toBe('thumb-bytes');
});

test('keeps the public conversion and the disk when writing to the target disk fails', function (): void {
    $media = mediaWithPublicConversion($this->user, 'local');
    $path = $media->getPathRelativeToRoot('thumb');

    config(['filesystems.disks.unwritable' => ['driver' => 'local', 'root' => '/dev/null/unwritable']]);
    $media->disk = 'unwritable';
    $media->saveQuietly();

    $this->artisan('flux:move-private-media-conversions')
        ->expectsOutputToContain('Media that could not be moved: 1')
        ->assertFailed();

    expect($media->refresh()->conversions_disk)->toBe('public')
        ->and(Storage::disk('public')->get($path))->toBe('thumb-bytes');
});

test('keeps every public conversion when one of several files cannot be written', function (): void {
    $media = mediaWithPublicConversion($this->user, 'local');
    $thumb = $media->getPathRelativeToRoot('thumb');
    $preview = $media->getPathRelativeToRoot('preview');
    Storage::disk('public')->put($preview, 'preview-bytes');
    Storage::disk('local')->makeDirectory($thumb);

    $this->artisan('flux:move-private-media-conversions')
        ->expectsOutputToContain('Media that could not be moved: 1')
        ->assertFailed();

    expect($media->refresh()->conversions_disk)->toBe('public')
        ->and(Storage::disk('public')->get($preview))->toBe('preview-bytes')
        ->and(Storage::disk('public')->get($thumb))->toBe('thumb-bytes');
});
