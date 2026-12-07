<?php

use FluxErp\Actions\Media\DeleteMedia;
use FluxErp\Actions\Media\ReplaceMedia;
use FluxErp\Actions\Media\UpdateMedia;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Actions\MediaFolder\CreateMediaFolder;
use FluxErp\Actions\MediaFolder\DeleteMediaFolder;
use FluxErp\Actions\MediaFolder\UpdateMediaFolder;
use FluxErp\Models\Contact;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Models\Order;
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
    $order = Order::factory()->make();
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

test('forced media actions still work in a read-only folder', function (): void {
    $media = readOnlyFolderMedia($this->subfolder);
    lockFolder($this->folder);

    UpdateMedia::make(['id' => $media->getKey(), 'name' => 'renamed'])->force()->validate()->execute();
    DeleteMedia::make(['id' => $media->getKey()])->force()->validate()->execute();

    expect(Media::query()->whereKey($media->getKey())->exists())->toBeFalse();
});

test('deleting a read-only folder, a folder below one or a folder above one is refused', function (string $locked, string $deleted): void {
    lockFolder($this->{$locked});

    $errors = readOnlyErrors(fn () => DeleteMediaFolder::make(['id' => $this->{$deleted}->getKey()])
        ->validate()
        ->execute());

    expect($errors)->toHaveKey('id')
        ->and(MediaFolder::query()->whereKey([$this->folder->getKey(), $this->subfolder->getKey()])->count())
        ->toBe(2);
})->with([
    'locked folder' => ['folder', 'folder'],
    'below locked folder' => ['folder', 'subfolder'],
    'above locked folder' => ['subfolder', 'folder'],
]);

test('deleting a writable folder works', function (): void {
    DeleteMediaFolder::make(['id' => $this->subfolder->getKey()])->validate()->execute();

    expect(MediaFolder::query()->whereKey($this->subfolder->getKey())->exists())->toBeFalse();
});

test('a folder below a read-only folder cannot be moved or renamed', function (array $data): void {
    lockFolder($this->folder);

    $errors = readOnlyErrors(fn () => UpdateMediaFolder::make(array_merge(['id' => $this->subfolder->getKey()], $data))
        ->validate()
        ->execute());

    expect($errors)->toHaveKey('id')
        ->and($this->subfolder->fresh()->only(['name', 'parent_id']))
        ->toBe($this->subfolder->only(['name', 'parent_id']));
})->with([
    'rename' => [['name' => 'Renamed']],
    'move to root' => [['parent_id' => null, 'parent_collection' => 'default']],
]);

test('a read-only folder can still be unlocked', function (): void {
    lockFolder($this->folder);

    UpdateMediaFolder::make(['id' => $this->folder->getKey(), 'is_readonly' => false])->validate()->execute();

    expect($this->folder->fresh()->is_readonly)->toBeFalse();
});

test('a folder cannot be created below a subfolder of a read-only folder', function (): void {
    lockFolder($this->folder);

    $errors = readOnlyErrors(fn () => CreateMediaFolder::make([
        'name' => 'New',
        'parent_id' => $this->subfolder->getKey(),
        'model_type' => morph_alias(Contact::class),
        'model_id' => Contact::query()->value('id'),
    ])->validate()->execute());

    expect($errors)->toHaveKey('parent_id')
        ->and(MediaFolder::query()->where('name', 'New')->exists())->toBeFalse();
});
