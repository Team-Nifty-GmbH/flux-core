<?php

use FluxErp\Actions\Printing;
use FluxErp\Models\Communication;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

function printCommunicationView(Communication $communication, bool $html): mixed
{
    return Printing::make([
        'model_type' => $communication->getMorphClass(),
        'model_id' => $communication->getKey(),
        'view' => 'communication',
        'html' => $html,
        'preview' => ! $html,
    ])
        ->validate()
        ->execute();
}

test('the communication print keeps only embedded images of the mail', function (): void {
    $communication = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'to' => [],
    ]);
    $media = $communication->addMedia(UploadedFile::fake()->image('inline.png'))
        ->toMediaCollection('attachments');
    $pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    $communication->update([
        'html_body' => '<p>Hello</p>'
            . '<img src="http://127.0.0.1:9200/status" alt="local">'
            . '<img src="https://example.com/track.gif" alt="remote">'
            . '<img src="' . $pixel . '" alt="pixel">'
            . '<img src="' . $media->getUrl() . '" alt="attachment">',
    ]);

    $html = printCommunicationView($communication->fresh(), true)->toHtml();

    expect($html)
        ->toContain('<p>Hello</p>')
        ->toContain($pixel)
        ->toContain('data:image/png;base64,' . base64_encode(file_get_contents($media->getPath())))
        ->not->toContain('127.0.0.1:9200')
        ->not->toContain('example.com/track.gif')
        ->not->toContain($media->getUrl());
});

test('the communication print loads no resources from local or own hosts', function (): void {
    $communication = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'to' => [],
        'html_body' => '<p>Hello</p>',
    ]);

    $hosts = printCommunicationView($communication, false)
        ->pdf
        ->getDomPDF()
        ->getOptions()
        ->getAllowedRemoteHosts();

    expect($hosts)
        ->not->toContain('localhost')
        ->not->toContain('127.0.0.1')
        ->not->toContain(Str::after(config('app.url'), '://'));
});

test('the communication print loads no resources from own hosts when remote hosts are configured', function (): void {
    config(['dompdf.options.allowed_remote_hosts' => ['localhost', 'app.example.com']]);

    $communication = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'to' => [],
        'html_body' => '<p>Hello</p>',
    ]);

    expect(
        printCommunicationView($communication, false)
            ->pdf
            ->getDomPDF()
            ->getOptions()
            ->getAllowedRemoteHosts()
    )
        ->not->toContain('localhost')
        ->not->toContain('app.example.com');
});

test('the communication print renders a full mail document the same with and without images', function (): void {
    $communication = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'to' => [],
        'html_body' => '<html><head><title>Mail</title><link rel="stylesheet" href="https://example.com/a.css"></head>'
            . '<body><p>Hello</p><iframe><img src="http://127.0.0.1:9200/status"></iframe></body></html>',
    ]);

    expect(printCommunicationView($communication, true)->toHtml())
        ->toContain('<p>Hello</p>')
        ->not->toContain('127.0.0.1:9200')
        ->not->toContain('example.com/a.css')
        ->not->toContain('<title>Mail</title>');
});

test('the communication print keeps only raster images as data uris', function (): void {
    $svg = 'data:image/svg+xml;base64,' . base64_encode(
        '<svg xmlns="http://www.w3.org/2000/svg"><image href="file://' . base_path('composer.json') . '"/></svg>'
    );
    $disguised = 'data:image/png;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"></svg>');

    $communication = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'to' => [],
        'html_body' => '<p>Hello</p><img src="' . $svg . '"><img src="' . $disguised . '">'
            . '<image src="' . base_path('composer.json') . '">',
    ]);

    expect(printCommunicationView($communication, true)->toHtml())
        ->toContain('<p>Hello</p>')
        ->not->toContain($svg)
        ->not->toContain($disguised)
        ->not->toContain(base_path('composer.json'));
});
