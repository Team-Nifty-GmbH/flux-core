<?php

use FluxErp\Actions\Media\DeleteMedia;
use FluxErp\Actions\Media\ReplaceMedia;
use FluxErp\Actions\Media\UpdateMedia;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Models\Contact;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Queue::fake();
    Storage::fake(config('media-library.disk_name'));

    $contact = Contact::factory()->create();

    $this->folder = MediaFolder::create([
        'name' => 'Contracts',
        'model_type' => morph_alias(Contact::class),
        'model_id' => $contact->getKey(),
    ]);

    $this->subfolder = MediaFolder::create([
        'name' => 'Signed',
        'parent_id' => $this->folder->getKey(),
    ]);
});

function readOnlyFolderMedia(MediaFolder $folder): Media
{
    return $folder->addMedia(UploadedFile::fake()->createWithContent('old.txt', 'old content'))
        ->usingFileName('old.txt')
        ->toMediaCollection();
}

function lockFolder(MediaFolder $folder): void
{
    MediaFolder::query()->whereKey($folder->getKey())->update(['is_readonly' => true]);
}

function readOnlyErrors(Closure $run): array
{
    try {
        $run();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

test('media in a read-only folder or below one reports itself as read-only', function (): void {
    $media = readOnlyFolderMedia($this->folder);
    $subMedia = readOnlyFolderMedia($this->subfolder);

    expect($media->isReadOnly())->toBeFalse()
        ->and($subMedia->isReadOnly())->toBeFalse();

    lockFolder($this->folder);

    expect($media->fresh()->isReadOnly())->toBeTrue()
        ->and($subMedia->fresh()->isReadOnly())->toBeTrue();
});

test('media in a read-only collection reports itself as read-only', function (): void {
    $order = FluxErp\Models\Order::factory()->make();
    $media = app(Media::class)->forceFill(['collection_name' => 'invoice']);
    $media->setRelation('model', $order);

    expect($media->isReadOnly())->toBeTrue()
        ->and($media->forceFill(['collection_name' => 'attachments'])->isReadOnly())->toBeFalse();
});

test('upload into a read-only folder is refused', function (string $target): void {
    $target = $this->{$target};
    lockFolder($this->folder);

    $errors = readOnlyErrors(fn () => UploadMedia::make([
        'model_type' => morph_alias(MediaFolder::class),
        'model_id' => $target->getKey(),
        'media' => UploadedFile::fake()->createWithContent('new.txt', 'new'),
    ])->validate()->execute());

    expect($errors)->toHaveKey('model_id')
        ->and(Media::query()->count())->toBe(0);
})->with(['folder', 'subfolder']);

test('upload into a writable folder works', function (): void {
    $media = UploadMedia::make([
        'model_type' => morph_alias(MediaFolder::class),
        'model_id' => $this->subfolder->getKey(),
        'media' => UploadedFile::fake()->createWithContent('new.txt', 'new'),
    ])->validate()->execute();

    expect($media->model_id)->toBe($this->subfolder->getKey());
});

test('replacing media in a read-only folder is refused', function (string $folder): void {
    $media = readOnlyFolderMedia($this->{$folder});
    lockFolder($this->folder);

    $errors = readOnlyErrors(fn () => ReplaceMedia::make([
        'id' => $media->getKey(),
        'media' => UploadedFile::fake()->createWithContent('new.txt', 'new content'),
    ])->validate()->execute());

    expect($errors)->toHaveKey('collection_name')
        ->and(Media::query()->pluck('id')->all())->toBe([$media->getKey()])
        ->and(Storage::disk($media->disk)->get($media->getPathRelativeToRoot()))->toBe('old content');
})->with(['folder', 'subfolder']);

test('replacing media in a writable folder works', function (): void {
    $media = readOnlyFolderMedia($this->subfolder);

    $new = ReplaceMedia::make([
        'id' => $media->getKey(),
        'media' => UploadedFile::fake()->createWithContent('new.txt', 'new content'),
    ])->validate()->execute();

    expect(Storage::disk($new->disk)->get($new->getPathRelativeToRoot()))->toBe('new content');
});

test('renaming media in a read-only folder is refused', function (string $folder): void {
    $media = readOnlyFolderMedia($this->{$folder});
    $path = $media->getPathRelativeToRoot();
    lockFolder($this->folder);

    $errors = readOnlyErrors(fn () => UpdateMedia::make([
        'id' => $media->getKey(),
        'name' => 'renamed',
        'file_name' => 'renamed',
    ])->validate()->execute());

    expect($errors)->toHaveKey('collection_name')
        ->and($media->fresh()->only(['name', 'file_name']))->toBe($media->only(['name', 'file_name']))
        ->and(Storage::disk($media->disk)->exists($path))->toBeTrue();
})->with(['folder', 'subfolder']);

test('renaming media in a writable folder works', function (): void {
    $media = readOnlyFolderMedia($this->subfolder);

    UpdateMedia::make(['id' => $media->getKey(), 'name' => 'renamed'])->validate()->execute();

    expect($media->fresh()->name)->toBe('renamed');
});

test('deleting media in a read-only folder is refused', function (string $folder): void {
    $media = readOnlyFolderMedia($this->{$folder});
    lockFolder($this->folder);

    $errors = readOnlyErrors(fn () => DeleteMedia::make(['id' => $media->getKey()])->validate()->execute());

    expect($errors)->toHaveKey('collection_name')
        ->and(Media::query()->whereKey($media->getKey())->exists())->toBeTrue()
        ->and(Storage::disk($media->disk)->exists($media->getPathRelativeToRoot()))->toBeTrue();
})->with(['folder', 'subfolder']);

test('deleting media in a writable folder works', function (): void {
    $media = readOnlyFolderMedia($this->subfolder);

    DeleteMedia::make(['id' => $media->getKey()])->validate()->execute();

    expect(Media::query()->whereKey($media->getKey())->exists())->toBeFalse();
});
