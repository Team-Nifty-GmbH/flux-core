<?php

use FluxErp\Actions\Media\DeleteMediaCollection;
use FluxErp\Models\Contact;
use FluxErp\Models\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\Conversions\Events\ConversionHasBeenCompletedEvent;

beforeEach(function (): void {
    config(['queue.default' => 'sync', 'media-library.queue_connection_name' => 'sync']);

    Storage::fake('public');
    Storage::fake('local');

    $this->storedFiles = fn (): array => array_merge(
        Storage::disk('public')->allFiles(),
        Storage::disk('local')->allFiles(),
    );

    $this->contact = Contact::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create();

    $this->addImage = fn (string $collection = 'default'): Media => $this->contact
        ->addMedia(UploadedFile::fake()->image('photo.png', 20, 20))
        ->toMediaCollection($collection);
});

test('thumbnails are written and kept for existing media', function (): void {
    ($this->addImage)();

    expect(($this->storedFiles)())->toHaveCount(6);
});

test('media deleted while its thumbnails are generated leaves no files behind', function (): void {
    $deletedId = null;
    Event::listen(function (ConversionHasBeenCompletedEvent $event) use (&$deletedId): void {
        if (is_null($deletedId)) {
            $deletedId = $event->media->getKey();
            Media::query()->whereKey($deletedId)->first()->delete();
        }
    });

    ($this->addImage)();

    expect($deletedId)->not->toBeNull()
        ->and(Media::query()->whereKey($deletedId)->exists())->toBeFalse()
        ->and(($this->storedFiles)())->toBe([]);
});

test('deleting a media collection removes the files of its media only', function (): void {
    ($this->addImage)('pictures');
    ($this->addImage)('pictures.summer');
    $kept = ($this->addImage)('documents');

    DeleteMediaCollection::make([
        'model_type' => $this->contact->getMorphClass(),
        'model_id' => $this->contact->getKey(),
        'collection_name' => 'pictures',
    ])
        ->validate()
        ->execute();

    expect($this->contact->media()->pluck('id')->all())->toBe([$kept->getKey()])
        ->and(($this->storedFiles)())->toHaveCount(6)->each->toStartWith($kept->getKey() . '/');
});

test('a rolled back upload leaves no files behind', function (): void {
    $id = null;

    expect(function () use (&$id): void {
        DB::transaction(function () use (&$id): void {
            $id = ($this->addImage)()->getKey();

            throw new RuntimeException('failed later');
        });
    })->toThrow(RuntimeException::class, 'failed later');

    expect($id)->not->toBeNull()
        ->and(Media::query()->whereKey($id)->exists())->toBeFalse()
        ->and(($this->storedFiles)())->toBe([]);
});

test('a rolled back deletion keeps the files', function (): void {
    $media = ($this->addImage)();
    $files = ($this->storedFiles)();

    expect(function () use ($media): void {
        DB::transaction(function () use ($media): void {
            $media->delete();

            throw new RuntimeException('failed later');
        });
    })->toThrow(RuntimeException::class, 'failed later');

    expect(Media::query()->whereKey($media->getKey())->exists())->toBeTrue()
        ->and($files)->toHaveCount(6)
        ->and(($this->storedFiles)())->toBe($files);

    Media::query()->whereKey($media->getKey())->first()->delete();

    expect(($this->storedFiles)())->toBe([]);
});
