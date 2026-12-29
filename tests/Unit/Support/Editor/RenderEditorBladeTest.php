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
            . '<scr<script></script>ipt type="text/php">echo 2;</script>'
            . ($isTemplate ? '' : '<?php echo 3; ?>') . '<p>End</p>',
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

test('render_editor_blade does not render a template that carries php', function (string $template): void {
    expect(fn () => render_editor_blade($template, ['order' => new stdClass()], true))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'php tag' => '<p><?php echo 3; ?></p>',
    'entity encoded php directive' => '<p>@php echo 3; @endphp</p>',
    'function outside the list' => '<p>{{ php_uname() }}</p>',
    'variable placeholder' => '<p><span data-type="blade-variable" data-value="php_uname()">x</span></p>',
]);

test('render_editor_blade renders a registered variable whatever its expression calls', function (): void {
    EditorManager::mergeVariables(['Reversed' => 'strrev($order->name)'], path: 'guard_probe');

    $order = new stdClass();
    $order->name = 'abc';

    $result = (string) render_editor_blade(
        '<p><span data-type="blade-variable" data-value="strrev($order-&gt;name)">x</span></p>',
        ['order' => $order],
        true
    );

    expect($result)->toContain('cba');
});

test('render_editor_blade checks the text around a registered variable as it is rendered', function (string $template): void {
    EditorManager::mergeVariables(['Reversed' => 'strrev($order->name)'], path: 'guard_probe');

    $order = new stdClass();
    $order->name = 'abc';
    $variable = '<span data-type="blade-variable" data-value="strrev($order-&gt;name)">x</span>';

    expect(fn () => render_editor_blade(str_replace('VARIABLE', $variable, $template), ['order' => $order], true))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'split directive' => '@verbVARIABLEatim {{ php_uname() }} @endverbatim',
    'split comment' => '{!VARIABLE!-- {{ php_uname() }} --}}',
    'next to the variable' => 'VARIABLE{{ php_uname() }}',
    'same function outside the variable' => 'VARIABLE {{ strrev(php_uname()) }}',
]);

test('render_editor_blade renders a template pasted from word', function (): void {
    $result = (string) render_editor_blade(
        '<?xml:namespace prefix = "o" ns = "urn:schemas-microsoft-com:office:office" /><p>{{ $name }}</p>',
        ['name' => 'Text'],
        true
    );

    expect(trim($result))->toBe('<p>Text</p>');
});
