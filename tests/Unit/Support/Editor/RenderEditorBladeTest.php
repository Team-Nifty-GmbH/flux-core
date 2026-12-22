<?php

use FluxErp\Support\Editor\EditorManager;

beforeEach(function (): void {
    EditorManager::clearVariables();
});

test('render_editor_blade resolves new-format id to expression', function (): void {
    EditorManager::mergeVariables([
        'Name' => '$order->name',
    ], FluxErp\Models\Order::class);

    $morphAlias = morph_alias(FluxErp\Models\Order::class);
    $order = new stdClass();
    $order->name = 'Test-Value-123';

    $html = '<p>Nr: <span data-type="blade-variable" data-value="' . $morphAlias . '.name" data-label="Name">Name</span></p>';

    $result = render_editor_blade($html, ['order' => $order]);

    expect((string) $result)->toContain('Test-Value-123');
});

test('render_editor_blade does not evaluate an unregistered property path from stored text', function (): void {
    $order = new stdClass();
    $order->name = 'Old-Format-456';

    $html = '<p>Nr: <span data-type="blade-variable" data-value="$order->name" data-label="Name">Name</span></p>';

    $result = (string) render_editor_blade($html, ['order' => $order]);

    expect($result)
        ->not->toContain('Old-Format-456')
        ->toContain('data-type="blade-variable"');
});

test('render_editor_blade returns empty HtmlString for null input', function (): void {
    $result = render_editor_blade(null);

    expect((string) $result)->toBe('');
});

test('render_editor_blade preserves unresolvable variables', function (): void {
    $html = '<p><span data-type="blade-variable" data-value="$unknown->field" data-label="Unknown">Unknown</span></p>';

    $result = render_editor_blade($html, []);

    expect((string) $result)->toContain('data-type="blade-variable"');
});

test('render_editor_blade resolves an old-format placeholder holding a registered expression', function (): void {
    EditorManager::mergeVariables([
        'Name' => 'strtoupper($order->name)',
    ], FluxErp\Models\Order::class);

    $order = new stdClass();
    $order->name = 'registered';

    $html = '<p><span data-type="blade-variable" data-value="strtoupper($order-&gt;name)" data-label="Name">Name</span></p>';

    $result = (string) render_editor_blade($html, ['order' => $order]);

    expect($result)
        ->toContain('REGISTERED')
        ->not->toContain('data-type="blade-variable"');
});

test('render_editor_blade escapes the value of a placeholder', function (): void {
    EditorManager::mergeVariables(['Name' => '$order->name'], FluxErp\Models\Order::class);
    $order = new stdClass();
    $order->name = '<b>bold</b>';

    $html = '<p><span data-type="blade-variable" data-value="$order->name" data-label="Name">Name</span></p>';

    $result = (string) render_editor_blade($html, ['order' => $order]);

    expect($result)
        ->toContain('&lt;b&gt;bold&lt;/b&gt;')
        ->not->toContain('<b>bold</b>');
});

test('render_editor_blade does not evaluate an unregistered expression stored in a placeholder', function (): void {
    $order = new stdClass();
    $order->name = 'lower';

    $html = '<p><span data-type="blade-variable" data-value="strtoupper($order-&gt;name)" data-label="Name">Name</span></p>';

    $result = (string) render_editor_blade($html, ['order' => $order]);

    expect($result)
        ->not->toContain('LOWER')
        ->toContain('data-type="blade-variable"');
});

test('render_editor_blade does not run php blocks from stored text', function (): void {
    $result = (string) render_editor_blade('<p>@php echo strrev(\'detucexe\'); @endphp</p>');

    expect($result)
        ->not->toContain('executed')
        ->toContain('@php');
});

test('render_editor_blade does not evaluate echo statements from stored text', function (): void {
    $result = (string) render_editor_blade(
        '<p>{{ strtoupper(\'escaped\') }} {!! strtoupper(\'unescaped\') !!}</p>',
        ['order' => new stdClass()]
    );

    expect($result)
        ->not->toContain('ESCAPED')
        ->not->toContain('UNESCAPED')
        ->toContain('{!! strtoupper(\'unescaped\') !!}');
});

test('render_editor_blade keeps entity encoded markup encoded', function (): void {
    $result = (string) render_editor_blade('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>');

    expect($result)->not->toContain('<script>');
});

test('render_editor_blade evaluates blade for templates', function (): void {
    $order = new stdClass();
    $order->name = 'template';
    $order->invoice_number = 'RE-1';

    $result = (string) render_editor_blade(
        '<p>{{ strtoupper($order-&gt;name) }} @if($order->invoice_number)(Rg {{ $order->invoice_number }})@endif '
            . '<span data-type="blade-variable" data-value="strtoupper($order-&gt;invoice_number)" data-label="Nr">Nr</span></p>',
        ['order' => $order],
        true
    );

    expect($result)
        ->toContain('TEMPLATE')
        ->toContain('(Rg RE-1)')
        ->toContain('RE-1');
});

test('render_editor_blade removes scripts and php tags', function (bool $isTemplate): void {
    $result = (string) render_editor_blade(
        '<p>Text</p><SCRIPT type="text/php">echo 1;</SCRIPT>'
            . '<scr<script></script>ipt type="text/php">echo 2;</script><?php echo 3; ?><p>End</p>',
        [],
        $isTemplate
    );

    expect($result)
        ->toContain('<p>Text</p>')
        ->toContain('<p>End</p>')
        ->not->toMatch('/<script/i')
        ->not->toContain('<?php');
})->with([
    'stored text' => false,
    'template' => true,
]);

test('render_editor_blade resolves a variable id written as plain text placeholder in a template', function (): void {
    EditorManager::mergeVariables([
        'Name' => '$order->name',
    ], FluxErp\Models\Order::class);

    $morphAlias = morph_alias(FluxErp\Models\Order::class);
    $order = new stdClass();
    $order->name = 'Plain-Text-789';

    $result = (string) render_editor_blade('Nr: {{ ' . $morphAlias . '.name }}', ['order' => $order], true);

    expect($result)->toBe('Nr: Plain-Text-789');
});
