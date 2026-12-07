<?php

use FluxErp\Actions\Printing;
use FluxErp\Models\Communication;

function printCommunication(Communication $communication): string
{
    return Printing::make([
        'model_type' => $communication->getMorphClass(),
        'model_id' => $communication->getKey(),
        'view' => 'communication',
        'html' => true,
    ])
        ->validate()
        ->execute()
        ->toHtml();
}

test('the communication print view renders only safe markup of the mail', function (): void {
    $communication = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'to' => ['<img src="x" onerror="alert(1)">'],
        'html_body' => '<p>Hello <strong>you</strong></p><script>alert(2)</script>'
            . '<img src="x" onerror="alert(3)"><iframe src="https://example.com"></iframe>',
    ]);

    $html = printCommunication($communication);

    expect($html)
        ->toContain('<p>Hello <strong>you</strong></p>')
        ->toContain('&lt;img src=&quot;x&quot; onerror=&quot;alert(1)&quot;&gt;')
        ->not->toMatch('/<script/i')
        ->not->toMatch('/<[^>]*\\son\\w+\\s*=/i')
        ->not->toMatch('/<iframe/i');
});

test('the communication print view escapes a plain text body', function (): void {
    $communication = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'to' => [],
        'html_body' => null,
        'text_body' => "5 > 3 & 2\nLine two",
    ]);

    $html = printCommunication($communication);

    expect($html)->toContain("5 &gt; 3 &amp; 2<br />\nLine two");
});

test('the communication print view lists imported recipients', function (): void {
    $communication = Communication::factory()->create([
        'communication_type_enum' => 'mail',
        'to' => [
            ['personal' => 'Max', 'mail' => 'max@example.com', 'full' => 'Max <max@example.com>'],
            ['mail' => 'eva@example.com'],
            null,
        ],
        'text_body' => 'Hello',
    ]);

    expect(printCommunication($communication))
        ->toContain('Max &lt;max@example.com&gt;<br>eva@example.com<br>');
});
