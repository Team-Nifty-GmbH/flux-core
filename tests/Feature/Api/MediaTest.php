<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\Media;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Permission;
use FluxErp\Models\PriceList;
use FluxErp\Models\Project;
use FluxErp\Models\Task;
use FluxErp\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $project = Project::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    $this->task = Task::factory()->create([
        'project_id' => $project->getKey(),
    ]);
    $this->testFile = UploadedFile::fake()->image('TestFile.png');

    $this->permissions = [
        'download' => Permission::findOrCreate('api.media.private.{id}.get'),
        'upload' => Permission::findOrCreate('api.media.post'),
        'replace' => Permission::findOrCreate('api.media.{id}.post'),
        'update' => Permission::findOrCreate('api.media.put'),
        'delete' => Permission::findOrCreate('api.media.{id}.delete'),
        'download-multiple' => Permission::findOrCreate('api.media.download-multiple.get'),
    ];

    $this->media = Media::factory()->create([
        'model_type' => $this->task->getMorphClass(),
        'model_id' => $this->task->getKey(),
    ]);
});

test('delete media', function (): void {
    config(['logging.default' => 'database']);

    $this->user->givePermissionTo($this->permissions['delete']);
    Sanctum::actingAs($this->user, ['user']);

    $delete = $this->actingAs($this->user)->delete('/api/media/' . $this->media->getKey());
    $delete->assertNoContent();

    expect(DB::table('media')->where('id', $this->media->getKey())->exists())->toBeFalse();
    expect(DB::table('activity_log')
        ->where('subject_type', app(Media::class)->getMorphClass())
        ->where('subject_id', $this->media->getKey())
        ->where('event', 'deleted')
        ->exists())->toBeTrue();
});

test('delete media media not found', function (): void {
    $this->user->givePermissionTo($this->permissions['delete']);
    Sanctum::actingAs($this->user, ['user']);

    $nonExistentId = $this->media->getKey() + 1;
    $delete = $this->actingAs($this->user)->delete('/api/media/' . $nonExistentId);
    $delete->assertNotFound();
});

test('download media', function (): void {
    $media = createMedia([
        'disk' => 'public',
    ],
        $this->task,
        $this->testFile
    );
    $modelType = $this->task->getMorphClass();
    $queryParams = '?model_type=' . $modelType . '&model_id=' . $this->task->getKey();

    $download = $this->get('/api/media/' . $media->file_name . $queryParams);

    $download->assertOk();
});

test('download media file not found', function (): void {
    $modelType = $this->task->getMorphClass();
    $queryParams = '?model_type=' . $modelType . '&model_id=' . $this->task->getKey();

    $download = $this->get('/api/media/' . Str::random() . $this->media->file_name . $queryParams);

    $download->assertNotFound();
});

test('download media model type not found', function (): void {
    $this->user->givePermissionTo($this->permissions['download']);
    Sanctum::actingAs($this->user, ['user']);
    $queryParams = '?model_type=notExistingModelType' . Str::random() . '&model_id=' . $this->task->getKey();

    $response = $this->actingAs($this->user)->get('/api/media/filename' . $queryParams);

    $response->assertNotFound();
});

test('download media private media', function (): void {
    $media = createMedia([
        'disk' => 'local',
    ],
        $this->task,
        $this->testFile
    );

    $this->user->givePermissionTo($this->permissions['download']);
    Sanctum::actingAs($this->user, ['user']);

    $download = $this->actingAs($this->user)->get('/api/media/private/' . $media->getKey());

    $download->assertOk();
    $download->assertHeader('Content-Type', 'image/png');
    $download->assertDownload($media->file_name);
});

test('download media from a disk without local paths', function (): void {
    useRemoteMediaDisk();
    $media = $this->task
        ->addMediaFromString('remote content')
        ->usingFileName('remote file.txt')
        ->toMediaCollection('test');

    $this->user->givePermissionTo($this->permissions['download']);
    Sanctum::actingAs($this->user, ['user']);

    $download = $this->actingAs($this->user)->get('/api/media/private/' . $media->getKey());

    $download->assertOk();
    $download->assertDownload($media->file_name);
    expect($media->disk)->toBe('remote')
        ->and($download->streamedContent())->toBe('remote content');

    $base64 = $this->actingAs($this->user)->get('/api/media/private/' . $media->getKey() . '?as=base64');

    $base64->assertOk();
    expect($base64->json('data'))->toBe(base64_encode('remote content'));
});

test('download media public route', function (): void {
    $fileName = Str::uuid()->toString() . '.png';

    createMedia([
        'file_name' => $fileName,
        'disk' => 'public',
    ],
        $this->task,
        $this->testFile
    );
    $queryParams = $fileName . '?model_type=' . $this->task->getMorphClass() . '&model_id=' . $this->task->getKey();

    $download = $this->get('/api/media/' . $queryParams);

    $download->assertOk();
    $download->assertHeader('Content-Type', 'image/png');
    $download->assertDownload($fileName);
});

test('download media public route file not found', function (): void {
    $queryParams = '?model_type=' . $this->task->getMorphClass() . '&model_id=' . $this->task->getKey();

    $download = $this->get('/api/media/' . Str::random() . '.png' . $queryParams);
    $download->assertNotFound();
});

test('download media public route with format parameters', function (): void {
    $fileName = Str::uuid()->toString() . '.png';

    createMedia([
        'disk' => 'public',
        'file_name' => $fileName,
        'name' => $fileName,
    ],
        $this->task,
        $this->testFile
    );
    $queryParams = $fileName . '?model_type=' . $this->task->getMorphClass() . '&model_id=' . $this->task->getKey();

    $download = $this->get('/api/media/' . $queryParams . '&as=url');
    $download->assertOk();
    $responseData = json_decode($download->getContent(), true);
    expect($responseData)->toHaveKey('data');
    $this->assertStringContainsString('/storage/', $responseData['data']);

    $download = $this->get('/api/media/' . $queryParams . '&as=path');

    $download->assertOk();
    $responseData = json_decode($download->getContent(), true);
    expect($responseData)->toHaveKey('data');
    $this->assertStringContainsString('storage', $responseData['data']);
});

test('download media public route with model parameters', function (): void {
    $fileName = Str::uuid()->toString() . '.png';

    createMedia([
        'disk' => 'public',
        'file_name' => $fileName,
        'name' => $fileName,
    ],
        $this->task,
        $this->testFile
    );
    $queryParams = $fileName . '?model_type=' . $this->task->getMorphClass() . '&model_id=' . $this->task->getKey();

    $download = $this->get('/api/media/' . $queryParams);
    $download->assertOk();
    $download->assertHeader('Content-Type', 'image/png');
    $download->assertDownload($fileName);
});

test('download media thumbnail not generated', function (): void {
    $media = createMedia([
        'disk' => 'public',
        'generated_conversions' => [],
    ],
        $this->task,
        $this->testFile
    );
    $queryParams = '?model_type=' . $this->task->getMorphClass()
        . '&model_id=' . $this->task->getKey()
        . '&conversion=thumb';

    $download = $this->get('/api/media/' . $media->file_name . $queryParams);

    $download->assertNotFound();
});

test('download media unauthenticated private media', function (): void {
    $media = createMedia([
        'disk' => 'local',
    ],
        $this->task,
        $this->testFile
    );
    $queryParams = '?model_type=' . $this->task->getMorphClass() . '&model_id=' . $this->task->getKey();

    $this->actingAsGuest();
    $download = $this->get('/api/media/' . $media->file_name . $queryParams);

    $download->assertForbidden();
});

test('download media validation fails', function (): void {
    $this->user->givePermissionTo($this->permissions['download']);
    Sanctum::actingAs($this->user, ['user']);

    $fileName = Str::uuid()->toString();

    createMedia([
        'disk' => 'local',
        'file_name' => $fileName,
        'name' => $fileName,
    ],
        $this->task,
        $this->testFile
    );
    $queryParams = $fileName
        . '?model_type=' . $this->task->getMorphClass()
        . '&model_id=' . $this->task->getKey()
        . '&as=someInvalidValue';

    $response = $this->actingAs($this->user)->get('/api/media/' . $queryParams);

    $response->assertUnprocessable();
});

test('download media with categories', function (): void {
    $media = createMedia([
        'disk' => 'public',
        'custom_properties' => ['categories' => []],
    ],
        $this->task,
        $this->testFile
    );

    $queryParams = '?model_type=' . $this->task->getMorphClass() . '&model_id=' . $this->task->getKey();

    $download = $this->get('/api/media/' . $media->file_name . $queryParams);

    $download->assertOk();
    $download->assertHeader('Content-Type', 'image/png');
    $download->assertDownload($media->file_name);
});

test('download multiple media', function (): void {
    $mediaIds = [];

    for ($i = 0; $i < 2; $i++) {
        $media = createMedia([], $this->task, $this->testFile);
        $mediaIds[] = $media->getKey();
    }

    $this->user->givePermissionTo($this->permissions['download-multiple']);
    Sanctum::actingAs($this->user, ['user']);
    $queryParams = '?media[]=' . implode('&media[]=', $mediaIds);

    $response = $this->actingAs($this->user)->get('/api/media/download-multiple' . $queryParams);

    $response->assertOk();
    $response->assertHeader('Content-Type', 'application/octet-stream');
});

test('download multiple media mix public private', function (): void {
    $publicMedia = createMedia([
        'disk' => 'public',
    ],
        $this->task,
        $this->testFile
    );

    $privateMedia = createMedia([
        'disk' => 'local',
        'conversions_disk' => 'local',
    ],
        $this->task,
        $this->testFile
    );

    $this->user->givePermissionTo($this->permissions['download-multiple']);
    Sanctum::actingAs($this->user, ['user']);
    $queryParams = '?media[]=' . $publicMedia->getKey() . '&media[]=' . $privateMedia->getKey();

    $response = $this->actingAs($this->user)->get('/api/media/download-multiple' . $queryParams);

    $response->assertOk();
    $response->assertHeader('Content-Type', 'application/octet-stream');
});

test('download multiple media private permissions', function (): void {
    $media = createMedia([
        'disk' => 'local',
        'conversions_disk' => 'local',
    ],
        $this->task,
        $this->testFile
    );

    $this->actingAsGuest();
    $response = $this->get('/api/media/download-multiple?media[]=' . $media->getKey());
    $response->assertFound();
    $response->assertRedirect('/login');

    $this->user->givePermissionTo($this->permissions['download-multiple']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->get('/api/media/download-multiple?media[]=' . $media->getKey());

    $response->assertOk();
    $response->assertHeader('Content-Type', 'application/octet-stream');
});

test('download multiple media validation fails no ids', function (): void {
    $this->user->givePermissionTo($this->permissions['download-multiple']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->get('/api/media/download-multiple');

    $response->assertUnprocessable();
});

test('download multiple media validation fails nonexistent ids', function (): void {
    $this->user->givePermissionTo($this->permissions['download-multiple']);
    Sanctum::actingAs($this->user, ['user']);

    $nonExistentId = Media::query()->max('id') + 999;

    $response = $this->actingAs($this->user)->get('/api/media/download-multiple?ids[]=' . $nonExistentId);

    $response->assertUnprocessable();
});

test('download multiple media with custom filename', function (): void {
    $mediaIds = [];

    for ($i = 0; $i < 2; $i++) {
        $media = createMedia([], $this->task, $this->testFile);
        $mediaIds[] = $media->getKey();
    }

    $this->user->givePermissionTo($this->permissions['download-multiple']);
    Sanctum::actingAs($this->user, ['user']);

    $customFileName = 'custom-archive';
    $queryParams = '?file_name=' . $customFileName . '&media[]=' . implode('&media[]=', $mediaIds);
    $response = $this->actingAs($this->user)->get('/api/media/download-multiple' . $queryParams);

    $response->assertOk();
    $response->assertHeader('Content-Type', 'application/octet-stream');
    $response->assertHeader('Content-Disposition', 'attachment; filename="' . $customFileName . '.zip"');
});

test('download private media media not found', function (): void {
    $this->user->givePermissionTo($this->permissions['download']);
    Sanctum::actingAs($this->user, ['user']);

    $nonExistentId = $this->media->getKey() + 1;
    $download = $this->get('/api/media/private/' . $nonExistentId);
    $download->assertNotFound();
});

test('download private media thumbnail not generated', function (): void {
    $media = createMedia([
        'generated_conversions' => [],
    ],
        $this->task,
        $this->testFile
    );

    $this->user->givePermissionTo($this->permissions['download']);
    Sanctum::actingAs($this->user, ['user']);

    $queryParams = '?conversion=thumb';
    $download = $this->get('/api/media/private/' . $media->getKey() . $queryParams);
    $download->assertNotFound();
});

test('replace media', function (): void {
    $this->user->givePermissionTo($this->permissions['replace']);
    Sanctum::actingAs($this->user, ['user']);

    $file = UploadedFile::fake()->image('NewNotExistingTestFile.png');

    $replace = $this->actingAs($this->user)->post('/api/media/' . $this->media->getKey(), [
        'media' => $file,
    ]);
    $replace->assertOk();
});

test('replace media invalid file', function (): void {
    $this->user->givePermissionTo($this->permissions['replace']);
    Sanctum::actingAs($this->user, ['user']);

    $replace = $this->actingAs($this->user)->post('/api/media/' . $this->media->getKey(), [
        'media' => false,
    ]);
    $replace->assertUnprocessable();
});

test('replace media media not found', function (): void {
    $this->user->givePermissionTo($this->permissions['replace']);
    Sanctum::actingAs($this->user, ['user']);

    $nonExistentId = $this->media->getKey() + 1;

    $replace = $this->actingAs($this->user)->post('/api/media/' . $nonExistentId, ['media' => $this->testFile]);
    $replace->assertUnprocessable();
});

test('replace media validation fails', function (): void {
    $this->user->givePermissionTo($this->permissions['replace']);
    Sanctum::actingAs($this->user, ['user']);

    $replace = $this->actingAs($this->user)->post('/api/media/' . $this->media->getKey(), [
        'media' => true,
    ]);
    $replace->assertUnprocessable();
});

test('update media', function (): void {
    $this->user->givePermissionTo($this->permissions['update']);
    Sanctum::actingAs($this->user, ['user']);

    $data = [
        'id' => $this->media->getKey(),
        'collection' => Str::random(),
    ];

    $update = $this->actingAs($this->user)->put('/api/media/', $data);
    $update->assertOk();
});

test('update media validation fails', function (): void {
    $this->user->givePermissionTo($this->permissions['update']);
    Sanctum::actingAs($this->user, ['user']);

    $nonExistentId = $this->media->getKey() + 1;

    $data = [
        'id' => $nonExistentId,
    ];

    $update = $this->actingAs($this->user)->put('/api/media/', $data);
    $update->assertUnprocessable();
});

test('upload media collection read only', function (): void {
    $language = Language::factory()->create();
    $tenant = Tenant::factory()->create();
    $orderType = OrderType::factory()
        ->hasAttached(factory: $tenant, relationship: 'tenants')
        ->create([
            'order_type_enum' => OrderTypeEnum::Order,
        ]);
    $priceList = PriceList::factory()->create();
    $currency = Currency::factory()->create();

    $paymentType = PaymentType::factory()
        ->hasAttached(factory: $tenant, relationship: 'tenants')
        ->create();

    $contact = Contact::factory()
        ->hasAttached(factory: $tenant, relationship: 'tenants')
        ->create();
    $addresses = Address::factory()->count(2)->create([
        'contact_id' => $contact->getKey(),
    ]);

    $order = Order::factory()->create([
        'tenant_id' => $tenant->getKey(),
        'language_id' => $language->getKey(),
        'order_type_id' => $orderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'currency_id' => $currency->getKey(),
        'address_invoice_id' => $addresses->random()->getKey(),
        'address_delivery_id' => $addresses->random()->getKey(),
        'is_locked' => false,
    ]);

    $media = [
        'model_type' => $order->getMorphClass(),
        'model_id' => $order->getKey(),
        'media' => $this->testFile,
        'collection_name' => 'invoice',
    ];

    $this->user->givePermissionTo($this->permissions['upload']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->post('/api/media', $media);
    $response->assertUnprocessable();

    $response->assertJsonValidationErrorFor('collection_name');
});

test('upload media invalid file', function (): void {
    $media = [
        'model_type' => $this->task->getMorphClass(),
        'model_id' => $this->task->getKey(),
        'media' => ' ',
    ];

    $this->user->givePermissionTo($this->permissions['upload']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->post('/api/media', $media);
    $response->assertUnprocessable();
});

test('upload media model type not found', function (): void {
    $media = [
        'model_type' => 'ProjectTak',
        'model_id' => $this->task->getKey(),
        'media' => $this->testFile,
    ];

    $this->user->givePermissionTo($this->permissions['upload']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->post('/api/media', $media);
    $response->assertUnprocessable();
});

test('upload media not allowed model type', function (): void {
    $media = [
        'model_type' => morph_alias(Media::class),
        'model_id' => $this->task->getKey(),
        'media' => $this->testFile,
    ];

    $this->user->givePermissionTo($this->permissions['upload']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->post('/api/media', $media);
    $response->assertUnprocessable();
});

test('upload media public media', function (): void {
    $media = [
        'model_type' => $this->task->getMorphClass(),
        'model_id' => $this->task->getKey(),
        'media' => $this->testFile,
        'collection_name' => 'files',
        'disk' => 'public',
    ];

    $this->user->givePermissionTo($this->permissions['upload']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->post('/api/media', $media);
    $response->assertCreated();

    $uploadedMedia = $this->task->getMedia('files');
    expect($uploadedMedia)->not->toBeEmpty();
    expect(count($uploadedMedia))->toEqual(1);
    expect($uploadedMedia[0]->disk)->toEqual('public');
});

test('upload media task not found', function (): void {
    $media = [
        'model_type' => $this->task->getMorphClass(),
        'model_id' => $this->task->getKey() + 1,
        'media' => $this->testFile,
    ];

    $this->user->givePermissionTo($this->permissions['upload']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->post('/api/media', $media);
    $response->assertUnprocessable();
});

test('upload media to task', function (): void {
    $media = [
        'model_type' => $this->task->getMorphClass(),
        'model_id' => $this->task->getKey(),
        'media' => $this->testFile,
        'collection_name' => 'files',
    ];

    $this->user->givePermissionTo($this->permissions['upload']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->post('/api/media', $media);
    $response->assertCreated();

    $uploadedMedia = $this->task->getMedia('files');
    expect($uploadedMedia)->not->toBeEmpty();
    expect(count($uploadedMedia))->toEqual(1);
});

test('upload media validation fails', function (): void {
    $media = [
        'model_type' => $this->task->getMorphClass(),
        'model_id' => $this->task->getKey(),
        'media' => $this->testFile,
        'disk' => uniqid(),
    ];

    $this->user->givePermissionTo($this->permissions['upload']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->post('/api/media', $media);
    $response->assertUnprocessable();

    $response->assertJsonValidationErrors(['disk']);
});

function createMedia(array $attributes, Task $task, Illuminate\Http\Testing\File $file): Media
{
    $disk = data_get($attributes, 'disk', 'local');

    // The factory names files via fake()->word(), whose small pool produced
    // colliding file names across media rows and intermittently matched the
    // wrong row in DownloadMedia's file_name lookup.
    if (! array_key_exists('file_name', $attributes)) {
        $fileName = Str::uuid()->toString() . '.png';
        $attributes['name'] = $fileName;
        $attributes['file_name'] = $fileName;
    }

    Storage::fake($disk);

    /** @var Media $media */
    $media = Media::factory()
        ->create(
            array_merge(
                [
                    'model_type' => $task->getMorphClass(),
                    'model_id' => $task->getKey(),
                ],
                $attributes
            )
        );

    Storage::disk($disk)->put($media->getPathRelativeToRoot(), $file->getContent());

    return $media;
}

test('download media returns 404 when the physical file is missing', function (): void {
    $media = createMedia([
        'disk' => 'public',
    ],
        $this->task,
        $this->testFile
    );
    Storage::disk('public')->delete($media->getPathRelativeToRoot());
    $queryParams = '?model_type=' . $this->task->getMorphClass() . '&model_id=' . $this->task->getKey();

    $download = $this->get('/api/media/' . $media->file_name . $queryParams);

    $download->assertNotFound();
});
