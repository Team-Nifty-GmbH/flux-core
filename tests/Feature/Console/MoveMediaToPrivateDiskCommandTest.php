<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Jobs\ArtisanJob;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Employee;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config([
        'media-library.disk_name' => 'public',
        'media-library.queue_conversions_by_default' => false,
    ]);

    $this->order = orderForMediaMove();
});

function orderForMediaMove(): Order
{
    $contact = Contact::factory()->create();

    return Order::factory()->create([
        'address_invoice_id' => Address::factory()->create(['contact_id' => $contact->getKey()])->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => test()->defaultLanguage->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached(test()->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => test()->dbTenant->getKey(),
    ]);
}

function mediaOnPublicDisk(Model $model, string $collection = 'invoice'): Media
{
    return $model->addMedia(UploadedFile::fake()->image('document.png', 800, 600))
        ->toMediaCollection($collection, 'public');
}

function contentsOf(string $disk): array
{
    return collect(Storage::disk($disk)->allFiles())
        ->mapWithKeys(fn (string $file) => [$file => md5(Storage::disk($disk)->get($file))])
        ->all();
}

test('dry run reports and changes nothing', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $before = contentsOf('public');

    $this->artisan('flux:move-media-to-private-disk', ['--dry-run' => true])
        ->expectsOutputToContain('Media that would move: 1')
        ->expectsOutputToContain('Files that would move: ' . count($before))
        ->assertSuccessful();

    expect(contentsOf('public'))->toBe($before)
        ->and(contentsOf('local'))->toBe([])
        ->and($media->refresh()->disk)->toBe('public');
});

test('moves original and conversions and can run again', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $before = contentsOf('public');
    expect(count($before))->toBeGreaterThan(1);

    $this->artisan('flux:move-media-to-private-disk')
        ->expectsOutputToContain('Media moved: 1')
        ->assertSuccessful();

    expect(contentsOf('local'))->toEqual($before)
        ->and(contentsOf('public'))->toBe([])
        ->and($media->refresh())
        ->disk->toBe('local')
        ->conversions_disk->toBe('local')
        ->and($media->getUrl())->toContain('/media-private/')
        ->and($media->getUrl('thumb'))->toContain('/media-private/');

    $this->artisan('flux:move-media-to-private-disk')
        ->expectsOutputToContain('Media moved: 0')
        ->assertSuccessful();

    expect(contentsOf('local'))->toEqual($before);
});

test('moves media of deleted orders and of folders below an order', function (): void {
    $folder = app(MediaFolder::class)->create(['name' => 'documents']);
    $this->order->mediaFolders()->attach($folder->getKey());
    $inFolder = mediaOnPublicDisk($folder, 'default');
    $media = mediaOnPublicDisk($this->order);
    $this->order->deleteQuietly();

    $this->artisan('flux:move-media-to-private-disk')->assertSuccessful();

    expect($media->refresh()->disk)->toBe('local')
        ->and($inFolder->refresh()->disk)->toBe('local');
});

test('leaves product files, avatars and unknown models where they are', function (): void {
    mediaOnPublicDisk(Product::factory()->create(), 'images');
    mediaOnPublicDisk($this->user, 'avatar');
    $unknown = mediaOnPublicDisk($this->order);
    Media::query()->whereKey($unknown->getKey())->update(['model_type' => 'not_installed']);
    $before = contentsOf('public');

    $this->artisan('flux:move-media-to-private-disk')
        ->expectsOutputToContain('Media moved: 0')
        ->assertSuccessful();

    expect(contentsOf('public'))->toBe($before)
        ->and(contentsOf('local'))->toBe([]);
});

test('keeps the source and the disk when a copy fails and finishes on the next run', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $before = contentsOf('public');
    $path = $media->getPathRelativeToRoot();
    Storage::disk('local')->makeDirectory($path);

    $this->artisan('flux:move-media-to-private-disk')
        ->expectsOutputToContain('Media that could not be moved: 1')
        ->assertFailed();

    expect(contentsOf('public'))->toBe($before)
        ->and($media->refresh()->disk)->toBe('public');

    Storage::disk('local')->deleteDirectory($path);
    $this->artisan('flux:move-media-to-private-disk')->assertSuccessful();

    expect(contentsOf('local'))->toEqual($before)
        ->and(contentsOf('public'))->toBe([]);
});

test('replaces a partial copy of an interrupted run', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $before = contentsOf('public');
    Storage::disk('local')->put($media->getPathRelativeToRoot(), 'partial');

    $this->artisan('flux:move-media-to-private-disk')->assertSuccessful();

    expect(contentsOf('local'))->toEqual($before);
});

test('removes files left on the public disk after the switch without touching the current ones', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $this->artisan('flux:move-media-to-private-disk')->assertSuccessful();
    $current = contentsOf('local');

    Storage::disk('public')->put($media->refresh()->getPathRelativeToRoot(), 'outdated');
    Storage::disk('public')->put($media->getPathRelativeToRoot('thumb'), 'outdated');

    $this->artisan('flux:move-media-to-private-disk')->assertSuccessful();

    expect(contentsOf('public'))->toBe([])
        ->and(contentsOf('local'))->toEqual($current);
});

test('a missing original keeps its disk while its conversions move', function (): void {
    $media = mediaOnPublicDisk($this->order);
    Storage::disk('public')->delete($media->getPathRelativeToRoot());

    $this->artisan('flux:move-media-to-private-disk')->assertSuccessful();

    expect($media->refresh())
        ->disk->toBe('public')
        ->conversions_disk->toBe('local')
        ->and(contentsOf('public'))->toBe([]);
});

test('the update moves existing media and queues a second pass', function (): void {
    Queue::fake([ArtisanJob::class]);
    $media = mediaOnPublicDisk($this->order);

    (require flux_path('database/migrations/2026_12_21_000001_move_media_to_private_disk.php'))->up();

    expect($media->refresh()->disk)->toBe('local');
    Queue::assertPushed(ArtisanJob::class, 1);
});

test('moves media in custom collections and in subfolders of an employee', function (): void {
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2025-01-01',
    ]);
    $folder = app(MediaFolder::class)->create(['name' => 'custom']);
    $child = app(MediaFolder::class)->create(['name' => 'child', 'parent_id' => $folder->getKey()]);
    $grandchild = app(MediaFolder::class)->create(['name' => 'grandchild', 'parent_id' => $child->getKey()]);
    $employee->mediaFolders()->attach($folder->getKey());

    $media = [
        mediaOnPublicDisk($employee, 'custom'),
        mediaOnPublicDisk($this->order, 'invoice.custom.nested'),
        mediaOnPublicDisk($folder, $folder->slug),
        mediaOnPublicDisk($child, $child->slug),
        mediaOnPublicDisk($grandchild, $grandchild->slug),
    ];

    $this->artisan('flux:move-media-to-private-disk')
        ->expectsOutputToContain('Media moved: 5')
        ->assertSuccessful();

    foreach ($media as $item) {
        expect($item->refresh())
            ->disk->toBe('local')
            ->conversions_disk->toBe('local');
    }

    expect(contentsOf('public'))->toBe([]);
});
