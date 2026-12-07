<?php

use FluxErp\Actions\MailMessage\SendMail;
use FluxErp\Actions\Media\ReplaceMedia;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Actions\PurchaseInvoice\CreatePurchaseInvoice;
use FluxErp\Models\Media;
use FluxErp\Models\Permission;
use FluxErp\Models\Project;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\Task;
use Illuminate\Support\Facades\File as FileSystem;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\File\File;

beforeEach(function (): void {
    $this->task = Task::factory()->create([
        'project_id' => Project::factory()->create(['tenant_id' => $this->dbTenant->getKey()])->getKey(),
    ]);

    // a file on the server that is neither in the temp dir nor in the upload folder
    $this->outside = storage_path('framework/testing/media-source-' . uniqid() . '.txt');
    FileSystem::ensureDirectoryExists(dirname($this->outside));
    file_put_contents($this->outside, 'outside');
});

afterEach(function (): void {
    @unlink($this->outside);
});

function stagedTempFile(string $content = 'staged'): string
{
    $path = tempnam(sys_get_temp_dir(), 'flux_media_source_');
    file_put_contents($path, $content);

    return $path;
}

function uploadToTask(Task $task, array $data): UploadMedia
{
    return UploadMedia::make(array_merge([
        'model_type' => morph_alias(Task::class),
        'model_id' => $task->getKey(),
        'file_name' => 'file.txt',
    ], $data));
}

function validationErrors(Closure $callback): array
{
    try {
        $callback();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

test('a server path outside the staging area is refused', function (): void {
    $errors = validationErrors(fn () => uploadToTask($this->task, ['media' => $this->outside])->validate()->execute());

    expect($errors)->toHaveKey('media')
        ->and(Media::query()->where('model_type', morph_alias(Task::class))->exists())->toBeFalse();
});

test('a path that leaves the staging area through dot segments is refused', function (): void {
    $sneaky = sys_get_temp_dir() . str_repeat('/..', 12) . $this->outside;

    expect(file_exists($sneaky))->toBeTrue()
        ->and(validationErrors(fn () => uploadToTask($this->task, ['media' => $sneaky])->validate()))->toHaveKey('media');
});

test('a file staged in the temp directory is uploaded', function (): void {
    $media = uploadToTask($this->task, ['media' => stagedTempFile('hello')])->validate()->execute();

    expect($media->model_id)->toBe($this->task->getKey())
        ->and(file_get_contents($media->getPath()))->toBe('hello');
});

test('a file object handed over by server code is uploaded from anywhere', function (): void {
    $media = uploadToTask($this->task, ['media' => new File($this->outside)])->validate()->execute();

    expect(file_get_contents($media->getPath()))->toBe('outside');
});

test('an array is only accepted as a reference to existing media of a purchase invoice', function (): void {
    expect(validationErrors(fn () => uploadToTask($this->task, ['media' => ['id' => 1]])->validate()))
        ->toHaveKey('media');
});

test('a media type that is no string is refused', function (): void {
    expect(validationErrors(fn () => uploadToTask($this->task, [
        'media' => 'content',
        'media_type' => ['string'],
    ])->validate()))->toHaveKey('media_type');
});

test('a media type in capitals still reaches its source', function (): void {
    $media = uploadToTask($this->task, ['media' => 'content', 'media_type' => 'STRING'])->validate()->execute();

    expect(file_get_contents($media->getPath()))->toBe('content');
});

test('sources other than base64, url, string and stream are refused', function (): void {
    expect(validationErrors(fn () => uploadToTask($this->task, [
        'media' => stagedTempFile(),
        'media_type' => 'disk',
    ])->validate()))->toHaveKey('media_type');
});

test('a url is only accepted when the caller allows it', function (): void {
    $data = ['media' => 'http://127.0.0.1/file.txt', 'media_type' => 'url'];

    expect(validationErrors(fn () => uploadToTask($this->task, $data)->validate()))->toHaveKey('media_type')
        ->and(validationErrors(fn () => uploadToTask($this->task, $data)->allowUrl()->validate()))->toBe([]);
});

test('replacing media from a url is only accepted when the caller allows it', function (): void {
    $media = uploadToTask($this->task, ['media' => stagedTempFile('old')])->validate()->execute();
    $data = ['id' => $media->getKey(), 'media' => 'http://127.0.0.1/file.txt', 'media_type' => 'url'];

    expect(validationErrors(fn () => ReplaceMedia::make($data)->validate()))->toHaveKey('media_type')
        ->and(validationErrors(fn () => ReplaceMedia::make($data)->allowUrl()->validate()))->toBe([]);
});

test('base64 content larger than the media size limit is refused', function (): void {
    // not divisible by three, so the encoded length alone can not tell 31 from 32 bytes
    config(['media-library.max_file_size' => 31]);

    expect(validationErrors(fn () => uploadToTask($this->task, [
        'media' => base64_encode(str_repeat('a', 32)),
        'media_type' => 'base64',
    ])->validate()))->toHaveKey('media');

    $media = uploadToTask($this->task, [
        'media' => base64_encode(str_repeat('a', 31)),
        'media_type' => 'base64',
    ])->validate()->execute();

    expect(file_get_contents($media->getPath()))->toBe(str_repeat('a', 31));
});

test('replacing media refuses a server path outside the staging area', function (): void {
    $media = uploadToTask($this->task, ['media' => stagedTempFile('old')])->validate()->execute();

    expect(validationErrors(fn () => ReplaceMedia::make([
        'id' => $media->getKey(),
        'media' => $this->outside,
    ])->validate()->execute()))->toHaveKey('media')
        ->and(file_get_contents($media->fresh()->getPath()))->toBe('old');

    $replaced = ReplaceMedia::make(['id' => $media->getKey(), 'media' => new File(stagedTempFile('new'))])
        ->validate()
        ->execute();

    expect(file_get_contents($replaced->getPath()))->toBe('new');
});

test('a purchase invoice refuses a server path outside the staging area', function (): void {
    expect(validationErrors(fn () => CreatePurchaseInvoice::make(['media' => $this->outside])->validate()->execute()))
        ->toHaveKey('media')
        ->and(PurchaseInvoice::query()->exists())->toBeFalse();
});

test('the media api refuses a server path', function (): void {
    $this->user->givePermissionTo(Permission::findOrCreate('api.media.post'));
    Sanctum::actingAs($this->user, ['user']);

    $this->post('/api/media', [
        'model_type' => morph_alias(Task::class),
        'model_id' => $this->task->getKey(),
        'media' => $this->outside,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.media.0', fn ($message) => filled($message));

    expect(Media::query()->where('model_type', morph_alias(Task::class))->exists())->toBeFalse();
});

test('a mail refuses an attachment path outside the staging area', function (): void {
    Mail::fake();
    $data = [
        'to' => ['user@example.com'],
        'subject' => 'Subject',
        'html_body' => '<p>Body</p>',
        'queue' => false,
    ];

    foreach ([
        [['name' => 'outside.txt', 'path' => $this->outside]],
        [['name' => 'outside.txt', 'path' => $this->outside, 'media_type' => 'string']],
        [$this->outside],
    ] as $attachments) {
        expect(validationErrors(fn () => SendMail::make($data + ['attachments' => $attachments])->validate()))
            ->toHaveKey('attachments.0.path');
    }

    $staged = stagedTempFile();
    $action = SendMail::make($data + [
        'attachments' => [
            ['id' => 123, 'name' => 'invoice.pdf'],
            ['name' => 'file.txt', 'path' => $staged],
        ],
    ])->validate();

    expect($action->getData('attachments'))->toBe([
        ['id' => 123, 'name' => 'invoice.pdf'],
        ['name' => 'file.txt', 'path' => $staged],
    ]);
});
