<?php

use FluxErp\Actions\BlockedFile\BlockFile;
use FluxErp\Actions\Media\DeleteMedia;
use FluxErp\Actions\Media\DeleteMediaCollection;
use FluxErp\Livewire\Order\Attachments as OrderAttachments;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Permission;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Tests\Livewire\FolderTreeReadonlyTestClass;
use FluxErp\Tests\Livewire\FolderTreeTestClass;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->product = Product::factory()->create();

    $this->user->givePermissionTo([
        Permission::findOrCreate('action.media-folder.create', 'web'),
        Permission::findOrCreate('action.media-folder.update', 'web'),
    ]);
});

test('can create a folder below a collection', function (): void {
    Storage::fake('local');

    $this->product
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('images');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveFolder', [
            'parent_id' => Str::uuid()->toString(),
            'parent_collection' => 'images',
            'name' => 'New folder',
            'is_new' => true,
            'children' => [],
        ]);

    $folder = MediaFolder::query()
        ->where('name', 'New folder')
        ->firstOrFail();

    expect($folder->parent_collection)->toBe('images')
        ->and($folder->slug)->toBe('images.new_folder|' . $folder->getKey());

    $collectionNode = collect($this->product->refresh()->getMediaAsTree())
        ->firstWhere('slug', 'images');

    expect(data_get($collectionNode, 'children.*.id'))->toContain($folder->getKey());
});

test('can rename a folder below a collection', function (): void {
    $folder = MediaFolder::create([
        'name' => 'New folder',
        'parent_collection' => 'images',
    ]);
    $this->product->mediaFolders()->attach($folder->getKey());

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveFolder', [
            'id' => $folder->getKey(),
            'parent_id' => Str::uuid()->toString(),
            'parent_collection' => 'images',
            'name' => 'Renamed folder',
            'slug' => $folder->slug,
            'children' => [],
        ]);

    expect($folder->refresh()->name)->toBe('Renamed folder')
        ->and($folder->parent_collection)->toBe('images')
        ->and($folder->slug)->toBe('images.renamed_folder|' . $folder->getKey());
});

test('renders successfully', function (): void {
    Livewire::test(FolderTreeTestClass::class)
        ->assertOk();
});

test('can move media from one folder to another', function (): void {
    Storage::fake('local');

    $sourceFolder = MediaFolder::create([
        'name' => 'Source Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($sourceFolder->getKey());

    $targetFolder = MediaFolder::create([
        'name' => 'Target Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($targetFolder->getKey());

    $media = $sourceFolder
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('files');

    $mediaId = $media->getKey();
    $fileName = $media->file_name;

    $subject = [
        'id' => $mediaId,
        'name' => $media->name,
        'file_name' => $fileName,
        'collection_name' => $media->collection_name,
    ];

    $target = [
        'id' => $targetFolder->getKey(),
        'name' => $targetFolder->name,
        'slug' => $targetFolder->slug,
    ];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, null, null)
        ->assertReturned(true);

    $movedMedia = Media::query()
        ->where('model_type', morph_alias(MediaFolder::class))
        ->where('model_id', $targetFolder->getKey())
        ->where('file_name', $fileName)
        ->first();

    expect($movedMedia)->not->toBeNull()
        ->and($movedMedia->model_type)->toBe(morph_alias(MediaFolder::class))
        ->and($movedMedia->model_id)->toBe($targetFolder->getKey());
});

test('can move media from parent model to folder', function (): void {
    Storage::fake('local');

    $targetFolder = MediaFolder::create([
        'name' => 'Target Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($targetFolder->getKey());

    $media = $this->product
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('files');

    $fileName = $media->file_name;

    $subject = [
        'id' => $media->getKey(),
        'name' => $media->name,
        'file_name' => $fileName,
        'collection_name' => $media->collection_name,
    ];

    $target = [
        'id' => $targetFolder->getKey(),
        'name' => $targetFolder->name,
        'slug' => $targetFolder->slug,
    ];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, null, null)
        ->assertReturned(true);

    $movedMedia = Media::query()
        ->where('model_type', morph_alias(MediaFolder::class))
        ->where('model_id', $targetFolder->getKey())
        ->where('file_name', $fileName)
        ->first();

    expect($movedMedia)->not->toBeNull()
        ->and($movedMedia->model_type)->toBe(morph_alias(MediaFolder::class))
        ->and($movedMedia->model_id)->toBe($targetFolder->getKey());
});

test('same-folder drag keeps the existing media row', function (): void {
    Storage::fake('local');

    $folder = MediaFolder::create([
        'name' => 'Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($folder->getKey());

    $media = $folder
        ->addMedia(UploadedFile::fake()->image('a.jpg'))
        ->toMediaCollection('files');

    $subject = [
        'id' => $media->getKey(),
        'name' => $media->name,
        'file_name' => $media->file_name,
        'collection_name' => $media->collection_name,
    ];

    $target = [
        'id' => $folder->getKey(),
        'name' => $folder->name,
        'slug' => $folder->slug,
    ];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, null, null)
        ->assertReturned(true);

    // a same-folder drag must not recreate the media row with a new id
    expect(Media::query()->whereKey($media->getKey())->exists())->toBeTrue()
        ->and(Media::query()
            ->where('model_type', morph_alias(MediaFolder::class))
            ->where('model_id', $folder->getKey())
            ->count()
        )->toBe(1);
});

test('moving media between a folder and a fixed collection keeps the model attachment consistent', function (): void {
    Storage::fake('local');

    $folder = MediaFolder::create([
        'name' => 'Source Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($folder->getKey());

    $media = $folder
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection($folder->slug);

    $fileName = $media->file_name;

    $component = Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()]);

    // folder -> fixed collection on the owner model
    $component
        ->call(
            'moveItem',
            [
                'id' => $media->getKey(),
                'name' => $media->name,
                'file_name' => $fileName,
                'collection_name' => $media->collection_name,
            ],
            [
                'id' => Str::uuid()->toString(),
                'name' => 'Files',
                'slug' => 'files',
            ],
            null,
            null
        )
        ->assertReturned(true);

    $movedMedia = Media::query()
        ->where('file_name', $fileName)
        ->firstOrFail();

    expect($movedMedia->model_type)->toBe(morph_alias(Product::class))
        ->and($movedMedia->model_id)->toBe($this->product->getKey())
        ->and($movedMedia->collection_name)->toBe('files');

    $collectionNode = collect($this->product->refresh()->getMediaAsTree())
        ->firstWhere('slug', 'files');

    expect(data_get($collectionNode, 'children.*.id'))->toContain($movedMedia->getKey());

    // fixed collection -> back into the folder
    $component
        ->call(
            'moveItem',
            [
                'id' => $movedMedia->getKey(),
                'name' => $movedMedia->name,
                'file_name' => $fileName,
                'collection_name' => $movedMedia->collection_name,
            ],
            [
                'id' => $folder->getKey(),
                'name' => $folder->name,
                'slug' => $folder->slug,
            ],
            null,
            null
        )
        ->assertReturned(true);

    $returnedMedia = Media::query()
        ->where('file_name', $fileName)
        ->firstOrFail();

    expect($returnedMedia->model_type)->toBe(morph_alias(MediaFolder::class))
        ->and($returnedMedia->model_id)->toBe($folder->getKey())
        ->and($returnedMedia->collection_name)->toBe($folder->slug);

    $folderNode = collect($this->product->refresh()->getMediaAsTree())
        ->firstWhere('id', $folder->getKey());

    expect(data_get($folderNode, 'children.*.id'))->toContain($returnedMedia->getKey());
});

test('can move folder to another folder', function (): void {
    $parentFolder = MediaFolder::create([
        'name' => 'Parent Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($parentFolder->getKey());

    $childFolder = MediaFolder::create([
        'name' => 'Child Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($childFolder->getKey());

    $subject = [
        'id' => $childFolder->getKey(),
        'name' => $childFolder->name,
        'slug' => $childFolder->slug,
    ];

    $target = [
        'id' => $parentFolder->getKey(),
        'name' => $parentFolder->name,
        'slug' => $parentFolder->slug,
    ];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, $childFolder->slug, $parentFolder->slug)
        ->assertReturned(true);

    $childFolder->refresh();

    expect($childFolder->parent_id)->toBe($parentFolder->getKey());
});

test('cannot move to readonly folder', function (): void {
    Storage::fake('local');

    $sourceFolder = MediaFolder::create([
        'name' => 'Source Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($sourceFolder->getKey());

    $readonlyFolder = MediaFolder::create([
        'name' => 'Readonly Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
        'is_readonly' => true,
    ]);
    $this->product->mediaFolders()->attach($readonlyFolder->getKey());

    $media = $sourceFolder
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('files');

    $subject = [
        'id' => $media->getKey(),
        'name' => $media->name,
        'file_name' => $media->file_name,
        'collection_name' => $media->collection_name,
    ];

    $target = [
        'id' => $readonlyFolder->getKey(),
        'name' => $readonlyFolder->name,
        'slug' => $readonlyFolder->slug,
    ];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, null, null)
        ->assertReturned(false);

    $media->refresh();

    expect($media->model_id)->toBe($sourceFolder->getKey());
});

test('cannot move when component is readonly', function (): void {
    Storage::fake('local');

    $sourceFolder = MediaFolder::create([
        'name' => 'Source Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($sourceFolder->getKey());

    $targetFolder = MediaFolder::create([
        'name' => 'Target Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($targetFolder->getKey());

    $media = $sourceFolder
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('files');

    $subject = [
        'id' => $media->getKey(),
        'name' => $media->name,
        'file_name' => $media->file_name,
        'collection_name' => $media->collection_name,
    ];

    $target = [
        'id' => $targetFolder->getKey(),
        'name' => $targetFolder->name,
        'slug' => $targetFolder->slug,
    ];

    Livewire::test(FolderTreeReadonlyTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, null, null)
        ->assertReturned(false);

    $media->refresh();

    expect($media->model_id)->toBe($sourceFolder->getKey());
});

test('returns false when media not found', function (): void {
    $targetFolder = MediaFolder::create([
        'name' => 'Target Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($targetFolder->getKey());

    $subject = [
        'id' => 999999,
        'name' => 'nonexistent.jpg',
        'file_name' => 'nonexistent.jpg',
        'collection_name' => 'files',
    ];

    $target = [
        'id' => $targetFolder->getKey(),
        'name' => $targetFolder->name,
        'slug' => $targetFolder->slug,
    ];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, 'files', $targetFolder->slug)
        ->assertReturned(false);
});

test('returns false when subject path cannot be determined', function (): void {
    $targetFolder = MediaFolder::create([
        'name' => 'Target Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($targetFolder->getKey());

    $subject = [
        'id' => 1,
        'name' => 'test',
    ];

    $target = [
        'id' => $targetFolder->getKey(),
        'name' => $targetFolder->name,
        'slug' => $targetFolder->slug,
    ];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, null, $targetFolder->slug)
        ->assertReturned(false);
});

test('returns false when target path cannot be determined', function (): void {
    Storage::fake('local');

    $sourceFolder = MediaFolder::create([
        'name' => 'Source Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($sourceFolder->getKey());

    $media = $sourceFolder
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('files');

    $subject = [
        'id' => $media->getKey(),
        'name' => $media->name,
        'file_name' => $media->file_name,
        'collection_name' => $media->collection_name,
    ];

    $target = [
        'id' => 'string-id',
        'name' => 'Some Target',
    ];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, null, null)
        ->assertReturned(false);
});

test('moving media with dot in name does not create subfolder', function (): void {
    Storage::fake('local');

    $targetFolder = MediaFolder::create([
        'name' => 'Target Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($targetFolder->getKey());

    // Create media with a dot in the name (like "document.v2")
    $media = $this->product
        ->addMedia(UploadedFile::fake()->image('test.document.v2.jpg'))
        ->toMediaCollection('files');

    $fileName = $media->file_name;

    $subject = [
        'id' => $media->getKey(),
        'name' => $media->name, // This would be "test.document.v2"
        'file_name' => $fileName,
        'collection_name' => $media->collection_name,
    ];

    $target = [
        'id' => $targetFolder->getKey(),
        'name' => $targetFolder->name,
        'slug' => $targetFolder->slug,
    ];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, null, null)
        ->assertReturned(true);

    // Find the moved media
    $movedMedia = Media::query()
        ->where('model_type', morph_alias(MediaFolder::class))
        ->where('model_id', $targetFolder->getKey())
        ->where('file_name', $fileName)
        ->first();

    expect($movedMedia)->not->toBeNull();
    // Collection name should be the folder slug, NOT containing the file name with dots
    expect($movedMedia->collection_name)->toBe($targetFolder->slug)
        ->and($movedMedia->collection_name)->not->toContain('document');
});

test('cannot move folder to collection', function (): void {
    $folder = MediaFolder::create([
        'name' => 'Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($folder->getKey());

    $subject = [
        'id' => $folder->getKey(),
        'name' => $folder->name,
        'slug' => $folder->slug,
    ];

    $target = [
        'id' => 'collection-id',
        'name' => 'Some Collection',
        'collection_name' => 'files',
    ];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', $subject, $target, $folder->slug, 'files')
        ->assertReturned(false);
});

test('can delete collection with path string', function (): void {
    Storage::fake('local');

    // Give user permission to delete media collection
    $permission = Permission::findOrCreate('action.media-collection.delete', 'web');
    $this->user->givePermissionTo($permission);

    // Create media in a nested collection
    $this->product
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('images.subfolder');

    // Verify media exists
    expect(Media::where('collection_name', 'images.subfolder')->exists())->toBeTrue();

    // Delete using path string (as returned by getNodePath in JS)
    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('deleteCollection', 'virtual-folder-id', 'images.subfolder')
        ->assertReturned(true);

    // Verify media is deleted
    expect(Media::where('collection_name', 'images.subfolder')->exists())->toBeFalse();
});

test('can delete real media folder', function (): void {
    Storage::fake('local');

    // Give user permission to delete media folder
    $permission = Permission::findOrCreate('action.media-folder.delete', 'web');
    $this->user->givePermissionTo($permission);

    $folder = MediaFolder::create([
        'name' => 'Test Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($folder->getKey());

    // Verify folder exists
    expect(MediaFolder::whereKey($folder->getKey())->exists())->toBeTrue();

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('deleteCollection', $folder->getKey(), null)
        ->assertReturned(true);

    // Verify folder is deleted
    expect(MediaFolder::whereKey($folder->getKey())->exists())->toBeFalse();
});

test('can rename media', function (): void {
    Storage::fake('local');

    $permission = Permission::findOrCreate('action.media.update', 'web');
    $this->user->givePermissionTo($permission);

    $media = $this->product
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('images');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveMedia', [
            'id' => $media->getKey(),
            'name' => 'Renamed file',
            'file_name' => $media->file_name,
            'collection_name' => $media->collection_name,
        ])
        ->assertReturned(fn (mixed $returned): bool => data_get($returned, 'name') === 'Renamed file');

    expect($media->refresh())
        ->name->toBe('Renamed file')
        ->file_name->toBe('test.jpg');
});

test('cannot rename media of another model', function (): void {
    Storage::fake('local');

    $permission = Permission::findOrCreate('action.media.update', 'web');
    $this->user->givePermissionTo($permission);

    $foreignProduct = Product::factory()->create();
    $media = $foreignProduct
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('images');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveMedia', [
            'id' => $media->getKey(),
            'name' => 'Renamed file',
        ])
        ->assertReturned(false);

    expect($media->refresh()->name)->not->toBe('Renamed file');
});

test('the tree is rendered with the component instead of fetched afterwards', function (): void {
    $component = Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->assertOk();

    expect($component->get('mediaTree'))->not->toBeEmpty();

    $component->assertSeeHtml('$wire.mediaTree')
        ->assertDontSeeHtml('tree="$wire.getTree()"');
});

test('cannot move media out of a readonly folder', function (): void {
    Storage::fake('local');

    $readonlyFolder = MediaFolder::create([
        'name' => 'Readonly Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($readonlyFolder->getKey());

    $targetFolder = MediaFolder::create([
        'name' => 'Target Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($targetFolder->getKey());

    $media = $readonlyFolder
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('files');

    $readonlyFolder->update(['is_readonly' => true]);

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call(
            'moveItem',
            [
                'id' => $media->getKey(),
                'name' => $media->name,
                'file_name' => $media->file_name,
                'collection_name' => $media->collection_name,
            ],
            [
                'id' => $targetFolder->getKey(),
                'name' => $targetFolder->name,
                'slug' => $targetFolder->slug,
            ],
            null,
            null
        )
        ->assertReturned(false);

    expect($media->refresh()->model_id)->toBe($readonlyFolder->getKey());
});

test('cannot move media into a subfolder of a readonly folder', function (): void {
    Storage::fake('local');

    $sourceFolder = MediaFolder::create([
        'name' => 'Source Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
    ]);
    $this->product->mediaFolders()->attach($sourceFolder->getKey());

    $readonlyFolder = MediaFolder::create([
        'name' => 'Readonly Folder',
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
        'is_readonly' => true,
    ]);
    $this->product->mediaFolders()->attach($readonlyFolder->getKey());

    $subfolder = MediaFolder::create([
        'name' => 'Subfolder',
        'parent_id' => $readonlyFolder->getKey(),
    ]);

    $media = $sourceFolder
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('files');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call(
            'moveItem',
            [
                'id' => $media->getKey(),
                'name' => $media->name,
                'file_name' => $media->file_name,
                'collection_name' => $media->collection_name,
            ],
            [
                'id' => $subfolder->getKey(),
                'name' => $subfolder->name,
                'slug' => $subfolder->slug,
            ],
            null,
            null
        )
        ->assertReturned(false);

    expect($media->refresh()->model_id)->toBe($sourceFolder->getKey());
});

function folderTreeMediaNode(Media $media): array
{
    return [
        'id' => $media->getKey(),
        'name' => $media->name,
        'file_name' => $media->file_name,
        'collection_name' => $media->collection_name,
    ];
}

function folderTreeFolderNode(MediaFolder $folder): array
{
    return [
        'id' => $folder->getKey(),
        'name' => $folder->name,
        'slug' => $folder->slug,
    ];
}

test('media in a folder of another record cannot be renamed or moved through this tree', function (): void {
    Storage::fake('local');
    $this->user->givePermissionTo(Permission::findOrCreate('action.media.update', 'web'));

    $foreignProduct = Product::factory()->create();
    $foreignFolder = MediaFolder::create(['name' => 'Foreign']);
    $foreignProduct->mediaFolders()->attach($foreignFolder->getKey());
    $foreignSubfolder = MediaFolder::create(['name' => 'Foreign sub', 'parent_id' => $foreignFolder->getKey()]);

    $ownFolder = MediaFolder::create(['name' => 'Own']);
    $this->product->mediaFolders()->attach($ownFolder->getKey());

    $component = Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()]);

    foreach ([$foreignFolder, $foreignSubfolder] as $folder) {
        $media = $folder->addMedia(UploadedFile::fake()->image('test.jpg'))->toMediaCollection($folder->slug);

        $component
            ->call('saveMedia', ['id' => $media->getKey(), 'name' => 'Renamed'])
            ->assertReturned(false)
            ->call('moveItem', folderTreeMediaNode($media), folderTreeFolderNode($ownFolder), null, null)
            ->assertReturned(false);

        expect($media->refresh())
            ->name->not->toBe('Renamed')
            ->model_id->toBe($folder->getKey());
    }
});

test('own media cannot be moved into a folder of another record', function (): void {
    Storage::fake('local');

    $foreignFolder = MediaFolder::create(['name' => 'Foreign']);
    Product::factory()->create()->mediaFolders()->attach($foreignFolder->getKey());

    $media = $this->product->addMedia(UploadedFile::fake()->image('test.jpg'))->toMediaCollection('files');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', folderTreeMediaNode($media), folderTreeFolderNode($foreignFolder), null, null)
        ->assertReturned(false);

    expect($media->refresh())
        ->model_type->toBe(morph_alias(Product::class))
        ->model_id->toBe($this->product->getKey());
});

test('media in a subfolder of an own folder can be renamed through this tree', function (): void {
    Storage::fake('local');
    $this->user->givePermissionTo(Permission::findOrCreate('action.media.update', 'web'));

    $folder = MediaFolder::create(['name' => 'Own']);
    $this->product->mediaFolders()->attach($folder->getKey());
    $subfolder = MediaFolder::create(['name' => 'Own sub', 'parent_id' => $folder->getKey()]);
    $media = $subfolder->addMedia(UploadedFile::fake()->image('test.jpg'))->toMediaCollection($subfolder->slug);

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveMedia', ['id' => $media->getKey(), 'name' => 'Renamed'])
        ->assertReturned(fn (mixed $returned): bool => data_get($returned, 'name') === 'Renamed');

    expect($media->refresh()->name)->toBe('Renamed');
});

test('a collection id never matches a folder by its leading digits', function (): void {
    $folder = MediaFolder::create(['name' => 'Locked', 'is_readonly' => true, 'max_files' => 1]);
    $this->product->mediaFolders()->attach($folder->getKey());
    $collectionId = $folder->getKey() . 'a4f2b1-0b6c-4d1d-9f3a-2c5b7d8c9f01';

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('readOnly', $collectionId, 'files')
        ->assertReturned(false)
        ->call('hasSingleFile', $collectionId, 'files')
        ->assertReturned(false)
        ->call('readOnly', $folder->getKey(), 'files')
        ->assertReturned(true);
});

test('a collection holding a read-only folder cannot be renamed or moved', function (bool $lockSubfolder): void {
    $folder = MediaFolder::create(['name' => 'Docs', 'parent_collection' => 'files']);
    $this->product->mediaFolders()->attach($folder->getKey());
    $subfolder = MediaFolder::create(['name' => 'Signed', 'parent_id' => $folder->getKey()]);
    MediaFolder::query()
        ->whereKey(($lockSubfolder ? $subfolder : $folder)->getKey())
        ->update(['is_readonly' => true]);
    $collection = ['id' => Str::uuid()->toString(), 'name' => 'Files', 'slug' => 'files'];

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveFolder', array_merge($collection, ['name' => 'Renamed', 'path' => 'files']))
        ->assertReturned(false)
        ->call('moveItem', $collection, ['id' => Str::uuid()->toString(), 'name' => 'Images', 'slug' => 'images'], 'files', 'images')
        ->assertReturned(false);

    expect($folder->refresh()->parent_collection)->toBe('files');
})->with(['locked folder' => [false], 'locked subfolder' => [true]]);

test('a collection holding only writable folders can be renamed', function (): void {
    $folder = MediaFolder::create(['name' => 'Docs', 'parent_collection' => 'files']);
    $this->product->mediaFolders()->attach($folder->getKey());

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveFolder', [
            'id' => Str::uuid()->toString(),
            'name' => 'Renamed',
            'path' => 'files',
        ])
        ->assertReturned(fn (mixed $returned): bool => data_get($returned, 'slug') === 'renamed');

    expect($folder->refresh()->parent_collection)->toBe('renamed');
});

test('media of another record cannot be deleted or blocked through this tree', function (): void {
    Storage::fake('local');
    $this->user->givePermissionTo([
        Permission::findOrCreate('action.' . DeleteMedia::name(), 'web'),
        Permission::findOrCreate('action.' . BlockFile::name(), 'web'),
    ]);

    $media = Product::factory()->create()
        ->addMedia(UploadedFile::fake()->image('test.jpg'))
        ->toMediaCollection('images');
    $ownMedia = $this->product->addMedia(UploadedFile::fake()->image('own.jpg'))->toMediaCollection('images');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('delete', $media->getKey())
        ->assertReturned(false)
        ->call('blockFile', $media->getKey())
        ->assertReturned(false)
        ->call('delete', $ownMedia->getKey())
        ->assertReturned(true);

    expect(Media::query()->whereKey($media->getKey())->exists())->toBeTrue()
        ->and(Media::query()->whereKey($ownMedia->getKey())->exists())->toBeFalse();
});

test('nothing is moved or renamed into a read-only collection', function (): void {
    Storage::fake('local');
    $contact = Contact::factory()->create();
    $order = Order::factory()->create([
        'order_type_id' => OrderType::factory()->create()->getKey(),
        'address_invoice_id' => Address::factory()->create(['contact_id' => $contact->getKey()])->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ]);
    $media = $order->addMedia(UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF"))
        ->toMediaCollection('files');
    $invoice = $order->addMedia(UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\n%%EOF"))
        ->toMediaCollection('invoice');
    $this->user->givePermissionTo(Permission::findOrCreate('action.' . DeleteMediaCollection::name(), 'web'));

    Livewire::test(OrderAttachments::class, ['modelId' => $order->getKey()])
        ->call('deleteCollection', Str::uuid()->toString(), 'Invoice')
        ->assertReturned(false)
        ->call('moveItem', ['id' => Str::uuid()->toString(), 'name' => 'Invoice', 'slug' => 'INVOICE'], ['id' => Str::uuid()->toString(), 'name' => 'Files', 'slug' => 'files'], 'INVOICE', 'files')
        ->assertReturned(false)
        ->call('saveFolder', ['id' => Str::uuid()->toString(), 'name' => 'Archive', 'path' => 'Invoice'])
        ->assertReturned(false)
        ->call('moveItem', folderTreeMediaNode($media), ['id' => null, 'name' => 'Signature', 'slug' => 'Signature'], null, 'Signature')
        ->assertReturned(false)
        ->call('moveItem', folderTreeMediaNode($media), ['id' => null, 'name' => 'Invoice', 'slug' => 'invoice'], null, 'invoice')
        ->assertReturned(false)
        ->call('saveFolder', ['id' => Str::uuid()->toString(), 'name' => 'Invoice', 'path' => 'files'])
        ->assertReturned(false);

    expect($media->refresh()->collection_name)->toBe('files')
        ->and($invoice->fresh()?->collection_name)->toBe('invoice');
});

test('moving or deleting a collection only touches that collection and its subcollections', function (): void {
    Storage::fake('local');
    $this->user->givePermissionTo(Permission::findOrCreate('action.' . DeleteMediaCollection::name(), 'web'));

    $images = $this->product->addMedia(UploadedFile::fake()->image('a.jpg'))->toMediaCollection('images');
    $nested = $this->product->addMedia(UploadedFile::fake()->image('b.jpg'))->toMediaCollection('images.sub');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', ['id' => Str::uuid()->toString(), 'name' => 'Ima', 'slug' => 'ima'], ['id' => Str::uuid()->toString(), 'name' => 'Files', 'slug' => 'files'], 'ima', 'files')
        ->call('deleteCollection', Str::uuid()->toString(), 'image_')
        ->call('deleteCollection', Str::uuid()->toString(), '%');

    expect($images->fresh()?->collection_name)->toBe('images')
        ->and($nested->fresh()?->collection_name)->toBe('images.sub');
});

test('a collection can be renamed to a name with a quote', function (): void {
    Storage::fake('local');
    $media = $this->product->addMedia(UploadedFile::fake()->image('a.jpg'))->toMediaCollection('files.sub');
    $folder = MediaFolder::create(['name' => 'Docs', 'parent_collection' => 'files']);
    $this->product->mediaFolders()->attach($folder->getKey());

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveFolder', ['id' => Str::uuid()->toString(), 'name' => "Bob's", 'path' => 'files'])
        ->assertReturned(fn (mixed $returned): bool => data_get($returned, 'slug') === "bob's");

    expect($media->refresh()->collection_name)->toBe("bob's.sub")
        ->and($folder->refresh()->parent_collection)->toBe("bob's");
});

test('saving a translated collection folder without renaming it keeps the collection name', function (): void {
    app()->setLocale('de');

    $media = Media::factory()->create([
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
        'collection_name' => 'attachments',
    ]);

    $component = Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()]);
    $component->call('saveFolder', [
        'id' => Str::uuid()->toString(),
        'name' => 'Anhänge',
        'path' => 'attachments',
    ]);

    expect($media->refresh()->collection_name)->toBe('attachments');

    $component->call('saveFolder', [
        'id' => Str::uuid()->toString(),
        'name' => 'Belege',
        'path' => 'attachments',
    ]);

    expect($media->refresh()->collection_name)->toBe('belege');
});

test('moving a translated collection folder keeps its collection name', function (): void {
    app()->setLocale('de');

    $media = Media::factory()->create([
        'model_type' => morph_alias(Product::class),
        'model_id' => $this->product->getKey(),
        'collection_name' => 'attachments',
    ]);

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call(
            'moveItem',
            ['id' => Str::uuid()->toString(), 'name' => 'Anhänge', 'slug' => 'attachments'],
            ['id' => Str::uuid()->toString(), 'name' => 'Archive', 'slug' => 'archive'],
            'attachments',
            'archive'
        )
        ->assertReturned(true);

    expect($media->refresh()->collection_name)->toBe('archive.attachments');
});

function createProductMedia(Product $product, string $collectionName): Media
{
    return Media::factory()->create([
        'model_type' => morph_alias(Product::class),
        'model_id' => $product->getKey(),
        'collection_name' => $collectionName,
    ]);
}

test('keeps folder paths with quotes intact when renaming', function (): void {
    $folder = createProductMedia($this->product, "docs.it's");
    $child = createProductMedia($this->product, "docs.it's.sub");
    $sibling = createProductMedia($this->product, 'docs.other');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveFolder', [
            'id' => "docs.it's",
            'name' => "Owner's",
            'path' => "docs.it's",
        ])
        ->assertHasNoErrors();

    expect($folder->refresh()->collection_name)->toBe("docs.owner's")
        ->and($child->refresh()->collection_name)->toBe("docs.owner's.sub")
        ->and($sibling->refresh()->collection_name)->toBe('docs.other');
});

test('treats wildcard characters in folder paths literally when renaming', function (): void {
    $folder = createProductMedia($this->product, 'docs.a_b');
    $lookalike = createProductMedia($this->product, 'docs.axb');
    $lookalikeChild = createProductMedia($this->product, 'docs.axb.sub');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveFolder', [
            'id' => 'docs.a_b',
            'name' => 'Renamed',
            'path' => 'docs.a_b',
        ])
        ->assertHasNoErrors();

    expect($folder->refresh()->collection_name)->toBe('docs.renamed')
        ->and($lookalike->refresh()->collection_name)->toBe('docs.axb')
        ->and($lookalikeChild->refresh()->collection_name)->toBe('docs.axb.sub');
});

test('keeps folder paths with quotes intact when moving', function (): void {
    $folder = createProductMedia($this->product, "it's");
    $child = createProductMedia($this->product, "it's.sub");
    $sibling = createProductMedia($this->product, 'other');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', ['id' => "it's", 'name' => "it's"], ['id' => 'archive'], "it's", 'archive')
        ->assertReturned(true);

    expect($folder->refresh()->collection_name)->toBe("archive.it's")
        ->and($child->refresh()->collection_name)->toBe("archive.it's.sub")
        ->and($sibling->refresh()->collection_name)->toBe('other');
});

test('treats wildcard characters in folder paths literally when moving', function (): void {
    $folder = createProductMedia($this->product, 'a_b');
    $lookalike = createProductMedia($this->product, 'axb');
    $prefixed = createProductMedia($this->product, 'a_bc');
    $lookalikeChild = createProductMedia($this->product, 'axb.sub');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('moveItem', ['id' => 'a_b', 'name' => 'a b'], ['id' => 'archive'], 'a_b', 'archive')
        ->assertReturned(true);

    expect($folder->refresh()->collection_name)->toBe('archive.a_b')
        ->and($lookalike->refresh()->collection_name)->toBe('axb')
        ->and($prefixed->refresh()->collection_name)->toBe('a_bc')
        ->and($lookalikeChild->refresh()->collection_name)->toBe('axb.sub');
});

test('moving a collection next to one with the same name leaves a single node in the tree', function (): void {
    createProductMedia($this->product, 'drafts.reports.yearly');
    createProductMedia($this->product, 'archive.reports.monthly');

    $component = Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call(
            'moveItem',
            ['id' => Str::uuid()->toString(), 'name' => 'Reports', 'slug' => 'drafts.reports'],
            ['id' => Str::uuid()->toString(), 'name' => 'Archive', 'slug' => 'archive'],
            'drafts.reports',
            'archive'
        )
        ->assertReturned(true);

    $archive = collect($component->get('mediaTree'))->firstWhere('slug', 'archive');

    expect(data_get($archive, 'children.*.slug'))->toBe(['archive.reports'])
        ->and(data_get($archive, 'children.0.children.*.slug'))
        ->toEqualCanonicalizing(['archive.reports.monthly', 'archive.reports.yearly']);
});

test('renaming a collection to the name of a sibling leaves a single node in the tree', function (): void {
    createProductMedia($this->product, 'archive.reports');
    createProductMedia($this->product, 'archive.drafts');

    $component = Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveFolder', [
            'id' => Str::uuid()->toString(),
            'name' => 'Reports',
            'slug' => 'archive.drafts',
            'path' => 'archive.drafts',
        ]);

    $archive = collect($component->get('mediaTree'))->firstWhere('slug', 'archive');

    expect(data_get($archive, 'children.*.slug'))->toBe(['archive.reports'])
        ->and(data_get($archive, 'children.0.children'))->toHaveCount(2);
});

test('moving a collection takes the folders in its subcollections along', function (): void {
    createProductMedia($this->product, 'drafts.reports.yearly');

    $folder = MediaFolder::create([
        'name' => 'Receipts',
        'slug' => 'receipts',
        'parent_collection' => 'drafts.reports.yearly',
    ]);
    $this->product->mediaFolders()->attach($folder->getKey());

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call(
            'moveItem',
            ['id' => Str::uuid()->toString(), 'name' => 'Reports', 'slug' => 'drafts.reports'],
            ['id' => Str::uuid()->toString(), 'name' => 'Archive', 'slug' => 'archive'],
            'drafts.reports',
            'archive'
        )
        ->assertReturned(true);

    expect($folder->refresh()->parent_collection)->toBe('archive.reports.yearly');
});

test('saving a nested collection returns its full path as slug', function (string $name, string $slug): void {
    createProductMedia($this->product, 'reports');
    createProductMedia($this->product, 'archive.reports');

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call('saveFolder', [
            'id' => Str::uuid()->toString(),
            'name' => $name,
            'slug' => 'archive.reports',
            'path' => 'archive.reports',
        ])
        ->assertReturned(fn (array $folder): bool => data_get($folder, 'slug') === $slug);
})->with([
    'unchanged name' => ['Reports', 'archive.reports'],
    'new name' => ['Yearly', 'archive.yearly'],
]);

test('moving a collection keeps the slugs of folders with umlauts below it intact', function (): void {
    createProductMedia($this->product, 'drafts.reports');

    $parent = MediaFolder::create([
        'name' => 'Verträge',
        'parent_collection' => 'drafts.reports',
    ]);
    $this->product->mediaFolders()->attach($parent->getKey());
    $child = MediaFolder::create([
        'name' => 'Anhänge',
        'parent_id' => $parent->getKey(),
    ]);

    Livewire::test(FolderTreeTestClass::class, ['modelId' => $this->product->getKey()])
        ->call(
            'moveItem',
            ['id' => Str::uuid()->toString(), 'name' => 'Reports', 'slug' => 'drafts.reports'],
            ['id' => Str::uuid()->toString(), 'name' => 'Archive', 'slug' => 'archive'],
            'drafts.reports',
            'archive'
        )
        ->assertReturned(true);

    expect($parent->refresh()->slug)->toBe('archive.reports.verträge|' . $parent->getKey())
        ->and($child->refresh()->slug)
        ->toBe('archive.reports.verträge|' . $parent->getKey() . '.anhänge|' . $child->getKey());
});
