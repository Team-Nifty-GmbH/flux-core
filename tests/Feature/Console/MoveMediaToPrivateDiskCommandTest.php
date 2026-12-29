<?php

use FluxErp\Console\Commands\MoveMediaToPrivateDiskCommand;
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
use FluxErp\Settings\CoreSettings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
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

test('a second run that loaded the media before the first one moved it keeps the file', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $before = contentsOf('public');
    $stale = Media::query()->whereKey($media->getKey())->first();
    $command = new class() extends MoveMediaToPrivateDiskCommand
    {
        public function move(Media $media): void
        {
            $this->moveMedia($media, false);
        }
    };

    $command->move($media);
    // the copy of the slower run: its public files are still there when it starts
    foreach ($before as $file => $hash) {
        Storage::disk('public')->put($file, Storage::disk('local')->get($file));
    }
    $command->move($stale);

    expect(contentsOf('local'))->toEqual($before)
        ->and(contentsOf('public'))->toBe([])
        ->and($media->refresh()->disk)->toBe('local');
});

test('a switch that hits no row keeps the copy the record already points to', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $before = contentsOf('public');
    $command = new class() extends MoveMediaToPrivateDiskCommand
    {
        public function move(Media $media): void
        {
            $this->moveMedia($media, false);
        }

        protected function switchDisk(Media $media, array $attributes): bool
        {
            parent::switchDisk($media, $attributes);

            return false;
        }
    };

    expect(fn () => $command->move($media))->toThrow(RuntimeException::class)
        ->and(contentsOf('local'))->toEqual($before)
        ->and($media->refresh()->disk)->toBe('local');
});

test('points a record to its files when only the private disk still has them', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $this->artisan('flux:move-media-to-private-disk')->assertSuccessful();
    $current = contentsOf('local');
    Media::query()->whereKey($media->getKey())->update(['disk' => 'public', 'conversions_disk' => 'public']);

    $this->artisan('flux:move-media-to-private-disk')->assertSuccessful();

    expect($media->refresh())
        ->disk->toBe('local')
        ->conversions_disk->toBe('local')
        ->and(contentsOf('local'))->toEqual($current);
});

test('refuses to move when both disks are the same directory', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $before = contentsOf('public');
    config(['filesystems.disks.local' => [
        'driver' => 'local',
        'root' => Storage::disk('public')->path(''),
    ]]);
    Storage::forgetDisk('local');

    $this->artisan('flux:move-media-to-private-disk')->assertFailed();

    expect(contentsOf('public'))->toBe($before)
        ->and($media->refresh()->disk)->toBe('public');
});

test('stops after its time limit and queues the rest', function (): void {
    Queue::fake([ArtisanJob::class]);
    $first = mediaOnPublicDisk($this->order);
    $second = mediaOnPublicDisk($this->order, 'offer');

    $this->artisan('flux:move-media-to-private-disk', ['--max-seconds' => 0])->assertSuccessful();

    expect($first->refresh()->disk)->toBe('local')
        ->and($second->refresh()->disk)->toBe('public');

    $next = Queue::pushed(ArtisanJob::class)->sole();
    $next->handle();

    expect($second->refresh()->disk)->toBe('local');
});

test('the queued rest stays limited to the given media', function (): void {
    Queue::fake([ArtisanJob::class]);
    $first = mediaOnPublicDisk($this->order);
    $other = mediaOnPublicDisk($this->order, 'documents');
    $second = mediaOnPublicDisk($this->order, 'offer');

    $this->artisan('flux:move-media-to-private-disk', [
        '--media' => [$first->getKey(), $second->getKey()],
        '--max-seconds' => 0,
    ])->assertSuccessful();
    Queue::pushed(ArtisanJob::class)->sole()->handle();
    Queue::pushed(ArtisanJob::class)->last()->handle();

    expect($first->refresh()->disk)->toBe('local')
        ->and($second->refresh()->disk)->toBe('local')
        ->and($other->refresh()->disk)->toBe('public');
});

test('a dry run with a time limit queues nothing', function (): void {
    Queue::fake([ArtisanJob::class]);
    mediaOnPublicDisk($this->order);
    mediaOnPublicDisk($this->order, 'offer');

    $this->artisan('flux:move-media-to-private-disk', ['--dry-run' => true, '--max-seconds' => 0])
        ->expectsOutputToContain('Media that would move: 2')
        ->assertSuccessful();

    Queue::assertNotPushed(ArtisanJob::class);
});

test('media locked by another run is reported and left alone', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $before = contentsOf('public');
    Cache::shouldReceive('lock->block')->andThrow(new LockTimeoutException());

    $this->artisan('flux:move-media-to-private-disk')
        ->expectsOutputToContain('Media that could not be moved: 1')
        ->assertFailed();

    expect(contentsOf('public'))->toBe($before)
        ->and($media->refresh()->disk)->toBe('public');
});

test('runs daily without a time limit', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->sole(fn (Event $event): bool => str_contains((string) $event->command, 'flux:move-media-to-private-disk'));

    expect($event->expression)->toBe('30 3 * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->command)->not->toContain('--max-seconds');
});

test('moves nothing until moving is switched on', function (): void {
    $settings = app(CoreSettings::class);
    $settings->move_media_to_private_disk = false;
    $settings->save();
    $media = mediaOnPublicDisk($this->order);
    $before = contentsOf('public');

    $this->artisan('flux:move-media-to-private-disk')->assertSuccessful();
    $this->artisan('flux:move-media-to-private-disk', ['--media' => [$media->getKey()]])->assertSuccessful();
    $this->artisan('flux:move-media-to-private-disk', ['--dry-run' => true, '--enable' => true])
        ->expectsOutputToContain('Media that would move: 1');

    expect(app(CoreSettings::class)->move_media_to_private_disk)->toBeFalse()
        ->and(contentsOf('public'))->toBe($before)
        ->and(contentsOf('local'))->toBe([])
        ->and($media->refresh()->disk)->toBe('public');
});

test('switching it on moves the files and keeps later runs on', function (): void {
    Queue::fake([ArtisanJob::class]);
    $settings = app(CoreSettings::class);
    $settings->move_media_to_private_disk = false;
    $settings->save();
    $first = mediaOnPublicDisk($this->order);
    $second = mediaOnPublicDisk($this->order, 'offer');

    $this->artisan('flux:move-media-to-private-disk', ['--enable' => true, '--max-seconds' => 0])
        ->assertSuccessful();

    expect($first->refresh()->disk)->toBe('local')
        ->and($second->refresh()->disk)->toBe('public');

    Queue::pushed(ArtisanJob::class)->sole()->handle();

    expect($second->refresh()->disk)->toBe('local');
});

test('the update leaves moving off when there are files and on when there are none', function (): void {
    $migration = require flux_path(
        'database/settings/2026_12_25_000001_add_move_media_to_private_disk_to_core_settings.php'
    );
    $setting = fn (): Builder => DB::table('settings')
        ->where('group', 'flux')
        ->where('name', 'move_media_to_private_disk');

    // a database built from a schema dump has no settings rows
    $setting()->delete();
    $migration->up();
    expect(json_decode($setting()->value('payload')))->toBeTrue();

    $migration->down();
    mediaOnPublicDisk($this->order);
    $migration->up();
    expect(json_decode($setting()->value('payload')))->toBeFalse();
});

test('logs which files went from where to where', function (): void {
    $media = mediaOnPublicDisk($this->order);
    $files = array_keys(contentsOf('public'));
    $log = storage_path('logs/media-move.log');
    File::delete($log);

    $this->artisan('flux:move-media-to-private-disk')->assertSuccessful();

    $line = File::get($log);
    expect($line)->toContain('"media_id":' . $media->getKey())
        ->toContain('"from":"public"')
        ->toContain('"to":"local"')
        ->toContain('"changed":{"disk":"local","conversions_disk":"local"}');
    foreach ($files as $file) {
        expect($line)->toContain(json_encode($file, JSON_UNESCAPED_SLASHES));
    }
    File::delete($log);
});

test('reports the ids of media that could not be moved', function (): void {
    Exceptions::fake();
    $media = mediaOnPublicDisk($this->order);
    Storage::disk('local')->makeDirectory($media->getPathRelativeToRoot());

    $this->artisan('flux:move-media-to-private-disk')->assertFailed();

    Exceptions::assertReported(
        fn (RuntimeException $e): bool => str_contains($e->getMessage(), (string) $media->getKey())
            && ! str_contains($e->getMessage(), 'document')
    );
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
