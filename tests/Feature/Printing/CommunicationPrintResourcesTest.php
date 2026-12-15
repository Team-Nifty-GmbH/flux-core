<?php

use FluxErp\Actions\Printing;
use FluxErp\Models\Communication;
use Illuminate\Http\UploadedFile;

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

test('the communication print loads the template resources from own hosts but none from local hosts', function (): void {
    config(['app.url' => 'https://flux.example.com']);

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
        ->toContain('flux.example.com')
        ->not->toContain('localhost')
        ->not->toContain('127.0.0.1');
});

test('the communication print loads no local hosts when remote hosts are configured', function (): void {
    config(['dompdf.options.allowed_remote_hosts' => ['localhost', '127.0.0.1', 'app.example.com']]);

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
        ->toContain('app.example.com')
        ->not->toContain('localhost')
        ->not->toContain('127.0.0.1');
});

test('the communication print drops css urls from the mail', function (): void {
    $communication = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'to' => [],
        'html_body' => '<p style="color: red; background-image: url(https://flux.example.com/track.gif)">Hello</p>'
            . '<div style="background: U\\52L(https://flux.example.com/escaped.gif)">World</div>',
    ]);

    expect(printCommunicationView($communication, true)->toHtml())
        ->toContain('Hello')
        ->toContain('World')
        ->toContain('color: red')
        ->not->toContain('flux.example.com/track.gif')
        ->not->toContain('flux.example.com/escaped.gif');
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
