<?php

use FluxErp\Actions\Media\ReplaceMedia;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Actions\MediaFolder\CreateMediaFolder;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\Address;
use FluxErp\Models\CalendarEvent;
use FluxErp\Models\Category;
use FluxErp\Models\Comment;
use FluxErp\Models\Communication;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\EmailTemplate;
use FluxErp\Models\Employee;
use FluxErp\Models\Lead;
use FluxErp\Models\Loan;
use FluxErp\Models\MediaFolder;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\Project;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\Resource;
use FluxErp\Models\SepaMandate;
use FluxErp\Models\SerialNumber;
use FluxErp\Models\Task;
use FluxErp\Models\Tenant;
use FluxErp\Models\Ticket;
use FluxErp\Models\Transaction;
use FluxErp\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config([
        'media-library.disk_name' => 'public',
        'media-library.queue_conversions_by_default' => false,
    ]);
});

function orderWithDocuments(): Order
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

function mediaDiskPdf(string $name = 'document.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%%EOF\n");
}

test('document collections resolve to the private disk', function (string $model, string $collection): void {
    expect(app($model)->getMediaDiskName($collection))->toBe('local');
})->with([
    [Order::class, 'invoice'],
    [Order::class, 'final-invoice'],
    [Order::class, 'refund'],
    [Order::class, 'payment-reminders'],
    [Order::class, 'signature'],
    [Order::class, 'offer'],
    [Order::class, 'order-confirmation'],
    [Order::class, 'delivery-note'],
    [Order::class, 'default'],
    [Order::class, 'invoice.custom.nested'],
    [Employee::class, 'custom'],
    [Employee::class, 'documents.custom'],
    [PurchaseInvoice::class, 'purchase_invoice'],
    [Transaction::class, 'attachment'],
    [SepaMandate::class, 'signed_mandate'],
    [Loan::class, 'contract'],
    [Employee::class, 'documents'],
    [Employee::class, 'default'],
    [Contact::class, 'default'],
    [Address::class, 'default'],
    [AbsenceRequest::class, 'default'],
    [CalendarEvent::class, 'default'],
    [Comment::class, 'default'],
    [Communication::class, 'default'],
    [Lead::class, 'default'],
    [Project::class, 'default'],
    [SerialNumber::class, 'default'],
    [Task::class, 'default'],
    [Ticket::class, 'default'],
    [User::class, 'default'],
]);

test('images and catalog files keep the public disk', function (string $model, string $collection): void {
    expect(app($model)->getMediaDiskName($collection))->toBe('public');
})->with([
    [Product::class, 'images'],
    [Product::class, 'default'],
    [Category::class, 'default'],
    [Resource::class, 'avatar'],
    [Tenant::class, 'logo'],
    [Tenant::class, 'logo_small'],
    [EmailTemplate::class, 'default'],
    [Contact::class, 'avatar'],
    [Employee::class, 'avatar'],
    [User::class, 'avatar'],
]);

test('a configured media disk other than public is used as it is', function (): void {
    config(['media-library.disk_name' => 's3']);

    expect(app(Order::class)->getMediaDiskName('invoice'))->toBe('s3')
        ->and(app(Product::class)->getMediaDiskName('default'))->toBe('s3')
        ->and(app(Order::class)->getMediaDiskName('signature'))->toBe('local');
});

test('uploading and replacing a document stores original and conversions on the private disk', function (): void {
    $order = orderWithDocuments();

    $media = UploadMedia::make([
        'model_type' => $order->getMorphClass(),
        'model_id' => $order->getKey(),
        'collection_name' => 'order-confirmation',
        'media' => UploadedFile::fake()->image('confirmation.png', 800, 600),
    ])
        ->validate()
        ->execute();

    expect($media->refresh())
        ->disk->toBe('local')
        ->conversions_disk->toBe('local')
        ->hasGeneratedConversion('thumb')->toBeTrue()
        ->and(Storage::disk('local')->exists($media->getPathRelativeToRoot('thumb')))->toBeTrue();

    $replaced = ReplaceMedia::make([
        'id' => $media->getKey(),
        'media' => UploadedFile::fake()->image('confirmation-2.png', 800, 600),
    ])
        ->validate()
        ->execute();

    expect($replaced->refresh()->disk)->toBe('local')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

test('moving media to an order stores it on the private disk', function (): void {
    $order = orderWithDocuments();
    $product = Product::factory()->create();

    $media = $product->addMedia(mediaDiskPdf())->toMediaCollection();
    expect($media->disk)->toBe('public');

    expect($media->move($order, 'invoice')->disk)->toBe('local');
});

test('a media folder uses the disk of the model its tree belongs to', function (): void {
    $order = orderWithDocuments();
    $product = Product::factory()->create();

    $folder = app(MediaFolder::class)->create(['name' => 'documents']);
    $child = app(MediaFolder::class)->create(['name' => 'child', 'parent_id' => $folder->getKey()]);
    $order->mediaFolders()->attach($folder->getKey());

    $catalog = app(MediaFolder::class)->create(['name' => 'catalog']);
    $product->mediaFolders()->attach($catalog->getKey());

    expect($folder->getMediaDiskName())->toBe('local')
        ->and($child->getMediaDiskName())->toBe('local')
        ->and($catalog->getMediaDiskName())->toBe('public');
});

test('files in custom folders and subfolders of an employee are stored on the private disk', function (): void {
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2025-01-01',
    ]);

    $createFolder = fn (string $name, ?int $parentId = null): MediaFolder => CreateMediaFolder::make([
        'name' => $name,
        'parent_id' => $parentId,
        'model_type' => $employee->getMorphClass(),
        'model_id' => $employee->getKey(),
    ])
        ->validate()
        ->execute();

    $folder = $createFolder('Custom');
    $child = $createFolder('Child', $folder->getKey());
    $grandchild = $createFolder('Grandchild', $child->getKey());

    foreach ([$folder, $child, $grandchild] as $target) {
        $media = UploadMedia::make([
            'model_type' => $target->getMorphClass(),
            'model_id' => $target->getKey(),
            'collection_name' => $target->slug,
            'media' => UploadedFile::fake()->image('document.png', 800, 600),
        ])
            ->validate()
            ->execute();

        expect($media->refresh())
            ->disk->toBe('local')
            ->conversions_disk->toBe('local');
    }

    expect(Storage::disk('public')->allFiles())->toBe([]);
});

test('only catalog models and branding keep media on the public disk by default', function (): void {
    $public = collect(Relation::morphMap())
        ->filter(fn (string $class): bool => str_starts_with($class, 'FluxErp\\Models\\')
            && method_exists($class, 'storesMediaPrivately')
            && $class !== MediaFolder::class
            && ! app($class)->storesMediaPrivately()
        )
        ->values()
        ->sort()
        ->values()
        ->all();

    expect($public)->toBe([
        Category::class,
        EmailTemplate::class,
        Product::class,
        Resource::class,
        Tenant::class,
    ]);
});
