<?php

use FluxErp\Models\Permission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $file = UploadedFile::fake()->image('TestFile.png');

    $this->media = $this->user->addMedia($file)
        ->usingFileName($this->filename = Str::random() . '.png')
        ->toMediaCollection();
});

test('download media', function (): void {
    $this->user->givePermissionTo(Permission::findOrCreate('media.{media}.{filename}.get', 'web'));

    $this->actingAs($this->user, 'web')->get('/media/' . $this->media->id . '/' . $this->filename)
        ->assertOk()
        ->assertDownload();
});

test('download media with non ascii filename keeps the umlaut', function (): void {
    $media = $this->user->addMedia(UploadedFile::fake()->image('TestFile.png'))
        ->usingFileName('Develon_Dozer_Polen-Militär-1.png')
        ->toMediaCollection();

    $url = URL::signedRoute('media.show', [
        'media' => $media->getKey(),
        'download' => 1,
    ]);

    $disposition = $this->get($url)
        ->assertOk()
        ->headers->get('Content-Disposition');

    expect($disposition)
        ->toContain("filename*=utf-8''Develon_Dozer_Polen-Milit%C3%A4r-1.png")
        ->toContain('filename=Develon_Dozer_Polen-Militar-1.png');
});

test('download from a local disk that provides temporary urls keeps the attachment header', function (): void {
    $media = $this->user->addMedia(UploadedFile::fake()->createWithContent('invoice.txt', 'invoice content'))
        ->toMediaCollection(diskName: 'local');
    Storage::disk('local')->buildTemporaryUrlsUsing(fn (): string => 'https://storage.example.com/invoice.txt');

    $response = $this->get(URL::signedRoute('media.show', ['media' => $media->getKey(), 'download' => 1]))
        ->assertOk()
        ->assertDownload('invoice.txt');

    expect($response->streamedContent())->toBe('invoice content');
});

test('viewing a file from a local disk that provides temporary urls redirects to it', function (): void {
    $media = $this->user->addMedia(UploadedFile::fake()->createWithContent('invoice.txt', 'invoice content'))
        ->toMediaCollection(diskName: 'local');
    Storage::disk('local')->buildTemporaryUrlsUsing(fn (): string => 'https://storage.example.com/invoice.txt');

    $this->get(URL::signedRoute('media.show', ['media' => $media->getKey()]))
        ->assertRedirect('https://storage.example.com/invoice.txt');
});

test('download from a remote disk redirects with the attachment header', function (): void {
    $media = $this->user->addMedia(UploadedFile::fake()->createWithContent('invoice.txt', 'invoice content'))
        ->toMediaCollection(diskName: 'local');
    Storage::disk('local')->buildTemporaryUrlsUsing(
        fn (string $path, DateTimeInterface $expiration, array $options): string => 'https://storage.example.com/?'
            . http_build_query($options)
    );
    config(['filesystems.disks.local.driver' => 's3']);

    $location = $this->get(URL::signedRoute('media.show', ['media' => $media->getKey(), 'download' => 1]))
        ->assertRedirect()
        ->headers->get('Location');

    expect(urldecode($location))->toContain('ResponseContentDisposition=attachment; filename=invoice.txt');
});

test('download media media not found', function (): void {
    $this->media->delete();

    $this->user->givePermissionTo(Permission::findOrCreate('media.{media}.{filename}.get', 'web'));

    $this->actingAs($this->user, 'web')->get('/media/' . $this->media->id . '/' . $this->filename)
        ->assertNotFound();
});

test('download media no user', function (): void {
    $this->actingAsGuest();

    $this->get('/media/' . $this->media->id . '/' . $this->filename)
        ->assertFound()
        ->assertRedirect(route('login'));
});

test('download media without permission', function (): void {
    Permission::findOrCreate('media.{media}.{filename}.get', 'web');

    $this->actingAs($this->user, 'web')->get('/media/' . $this->media->id . '/' . $this->filename)
        ->assertForbidden();
});

test('download media streams the file without buffering it whole', function (): void {
    // 4 MB, sparse: large enough that a single write would be visible as one flush.
    $path = tempnam(sys_get_temp_dir(), 'flux-media-');
    $handle = fopen($path, 'wb');
    ftruncate($handle, $size = 4 * 1024 * 1024);
    fclose($handle);

    $media = $this->user->addMedia($path)
        ->usingFileName('LargeFile.bin')
        ->toMediaCollection();

    $response = $this->get(URL::signedRoute('media.show', ['media' => $media->getKey()]))
        ->assertOk()
        ->baseResponse;

    $flushes = [];
    ob_start(
        function (string $buffer) use (&$flushes): string {
            $flushes[] = strlen($buffer);

            return '';
        },
        1024 * 1024
    );

    $response->sendContent();

    ob_end_flush();

    expect(array_sum($flushes))->toBe($size)
        ->and(max($flushes))->toBeLessThan($size);
});
