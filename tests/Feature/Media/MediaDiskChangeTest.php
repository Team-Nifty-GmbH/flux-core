<?php

use FluxErp\Actions\Media\UpdateMedia;
use FluxErp\Actions\MediaFolder\UpdateMediaFolder;
use FluxErp\Actions\MediaFolder\UpdateMediaFolderModel;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Console\QueuedCommand;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config([
        'media-library.disk_name' => 'public',
        'media-library.queue_conversions_by_default' => false,
        'queue.default' => 'sync',
    ]);

    $contact = Contact::factory()->create();

    $this->order = Order::factory()->create([
        'address_invoice_id' => Address::factory()->create(['contact_id' => $contact->getKey()])->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
});

function publicMediaOf(Model $model, string $collection = 'default'): Media
{
    return $model->addMedia(UploadedFile::fake()->image('document.png', 80, 60))
        ->toMediaCollection($collection, 'public');
}

function assertOnLocalDisk(Media $media): void
{
    $media->refresh();

    expect($media->disk)->toBe('local')
        ->and(Storage::disk('local')->exists($media->getPathRelativeToRoot()))->toBeTrue()
        ->and(Storage::disk('public')->exists($media->getPathRelativeToRoot()))->toBeFalse();
}

test('the command only moves the given media', function (): void {
    $moved = publicMediaOf($this->order, 'invoice');
    $kept = publicMediaOf($this->order, 'offer');

    $this->artisan('flux:move-media-to-private-disk', ['--media' => [$moved->getKey()]])
        ->assertSuccessful();

    assertOnLocalDisk($moved);
    expect($kept->refresh()->disk)->toBe('public');
});

test('changing the collection moves the file to the disk of its owner', function (): void {
    $media = publicMediaOf($this->order);

    UpdateMedia::make([
        'id' => $media->getKey(),
        'collection_name' => 'attachments',
    ])
        ->validate()
        ->execute();

    assertOnLocalDisk($media);
});

test('a rolled back collection change leaves the file where the record points to', function (): void {
    $media = publicMediaOf($this->order);

    expect(fn () => DB::transaction(function () use ($media): void {
        UpdateMedia::make([
            'id' => $media->getKey(),
            'collection_name' => 'attachments',
        ])
            ->validate()
            ->execute();

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');

    expect($media->refresh()->disk)->toBe('public')
        ->and(Storage::disk('public')->exists($media->getPathRelativeToRoot()))->toBeTrue();
});

test('attaching a folder to a model moves the files of the folder and its subfolders', function (): void {
    $folder = app(MediaFolder::class)->create(['name' => 'documents']);
    $child = app(MediaFolder::class)->create(['name' => 'child', 'parent_id' => $folder->getKey()]);
    $inFolder = publicMediaOf($folder);
    $inChild = publicMediaOf($child);

    UpdateMediaFolderModel::make([
        'model_type' => morph_alias(Order::class),
        'model_id' => $this->order->getKey(),
        'media_folders' => [$folder->getKey()],
        'method' => 'sync',
    ])
        ->validate()
        ->execute();

    assertOnLocalDisk($inFolder);
    assertOnLocalDisk($inChild);
});

test('moving a folder below a folder of a model moves its files', function (): void {
    $orderFolder = app(MediaFolder::class)->create(['name' => 'order documents']);
    $this->order->mediaFolders()->attach($orderFolder->getKey());
    $folder = app(MediaFolder::class)->create(['name' => 'loose']);
    $media = publicMediaOf($folder);

    UpdateMediaFolder::make([
        'id' => $folder->getKey(),
        'parent_id' => $orderFolder->getKey(),
    ])
        ->validate()
        ->execute();

    assertOnLocalDisk($media);
});

test('moving the files of a folder is queued with a time limit', function (): void {
    Queue::fake([QueuedCommand::class]);
    $folder = app(MediaFolder::class)->create(['name' => 'documents']);
    $media = publicMediaOf($folder);

    $folder->moveMediaToPrivateDisk();

    Queue::assertPushed(QueuedCommand::class, function (QueuedCommand $job) use ($media): bool {
        [$command, $parameters] = (fn (): array => $this->data)->call($job);

        return $command === 'flux:move-media-to-private-disk'
            && $parameters === ['--media' => [$media->getKey()], '--max-seconds' => 45];
    });
});

test('files of a folder without a private owner stay public', function (): void {
    $parent = app(MediaFolder::class)->create(['name' => 'shared']);
    $folder = app(MediaFolder::class)->create(['name' => 'loose']);
    $media = publicMediaOf($folder);

    UpdateMediaFolder::make([
        'id' => $folder->getKey(),
        'parent_id' => $parent->getKey(),
    ])
        ->validate()
        ->execute();

    expect($media->refresh()->disk)->toBe('public')
        ->and(Storage::disk('public')->exists($media->getPathRelativeToRoot()))->toBeTrue();
});
