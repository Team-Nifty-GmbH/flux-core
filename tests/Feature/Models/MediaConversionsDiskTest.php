<?php

use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Models\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config(['flux.media.conversion' => 'public']);
});

test('conversions of a private original are stored on the disk of the original', function (): void {
    $media = UploadMedia::make([
        'model_type' => morph_alias($this->user::class),
        'model_id' => $this->user->getKey(),
        'media' => UploadedFile::fake()->image(Str::random() . '.png', 800, 600),
        'disk' => 'local',
    ])
        ->validate()
        ->execute();

    expect($media->refresh())
        ->disk->toBe('local')
        ->conversions_disk->toBe('local');
});

test('conversions of a public original stay on the configured conversions disk', function (): void {
    config(['flux.media.conversion' => 'local']);

    $media = UploadMedia::make([
        'model_type' => morph_alias($this->user::class),
        'model_id' => $this->user->getKey(),
        'media' => UploadedFile::fake()->image(Str::random() . '.png', 800, 600),
        'disk' => 'public',
    ])
        ->validate()
        ->execute();

    expect($media->refresh())
        ->disk->toBe('public')
        ->conversions_disk->toBe('local');
});

test('conversion url of a private original is a signed private route', function (): void {
    $media = $this->user->addMedia(UploadedFile::fake()->image('original.png', 800, 600))
        ->storingConversionsOnDisk('public')
        ->toMediaCollection(diskName: 'local');

    $media->generated_conversions = ['thumb_400x400' => true];
    $media->save();

    $url = Media::query()->whereKey($media->getKey())->first()->getUrl('thumb_400x400');

    expect($url)
        ->toContain('/media-private/' . $media->getKey() . '/')
        ->toContain('conversion=thumb_400x400')
        ->toContain('signature=');
});
