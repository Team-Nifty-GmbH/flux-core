<?php

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Models\Widget;
use Livewire\Component;
use function Livewire\on;

afterEach(function (): void {
    Closure::bind(fn () => Dashboard::$registeredPresets = [], null, Dashboard::class)();
});

test('dashboard loads without js errors', function (): void {
    visit(route('dashboard'))
        ->assertRoute('dashboard')
        ->assertNoSmoke();
});

test('loading the dashboard sends no property update', function (): void {
    $updates = [];
    on('update', function (Component $component, string $path) use (&$updates): void {
        $updates[] = $path;
    });

    $page = visit(route('dashboard'))
        ->assertRoute('dashboard')
        ->assertNoSmoke();

    $page->script(<<<'JS'
        async () => await Alpine.$data(document.querySelector('[x-data="dashboard()"]')).$wire.$commit()
    JS);

    expect($updates)->toBe([]);
});

test('dashboard renders grid container', function (): void {
    visit(route('dashboard'))
        ->assertRoute('dashboard')
        ->assertNoSmoke()
        ->assertScript("!!document.querySelector('.grid-stack')");
});

test('dashboard widget add button exists in edit mode', function (): void {
    visit(route('dashboard'))
        ->assertRoute('dashboard')
        ->assertNoSmoke()
        ->assertScript(<<<'JS'
            (() => {
                const buttons = document.querySelectorAll('button');
                return Array.from(buttons).some(b =>
                    b.querySelector('[class*="pencil"]') ||
                    b.getAttribute('x-on:click')?.includes('editGridMode')
                );
            })()
        JS);
});

test('the same widget can be added twice in a row', function (): void {
    $page = visit(route('dashboard'))
        ->assertRoute('dashboard')
        ->assertNoSmoke();

    $page->script(<<<'JS'
        () => document.querySelector('button[x-on\\:click="editGridMode(true)"]').click()
    JS);
    $page->script(<<<'JS'
        () => document.querySelector('button[x-on\\:click="$tsui.open.modal(\'widget-list\')"]').click()
    JS);
    waitForElement($page, '#widget-list [x-on\\\\:click="toggleSelect(node)"]');

    $leaf = <<<'JS'
        Array.from(document.querySelectorAll('#widget-list [x-on\\:click="toggleSelect(node)"]'))
            .find((el) => ! Alpine.$data(el).node.children)
    JS;
    $count = "document.querySelectorAll('.grid-stack > .grid-stack-item').length";

    $page->script(<<<'JS'
        () => {
            const nodes = document.querySelectorAll('#widget-list [x-on\\:click="toggleSelect(node)"]');
            if (! Array.from(nodes).some((el) => ! Alpine.$data(el).node.children)) {
                nodes[0].querySelector('i').click();
            }
        }
    JS);
    waitForCondition($page, "() => !! {$leaf}");

    $before = $page->script("() => {$count}");

    $page->script("() => {$leaf}.click()");
    waitForCondition($page, "() => {$count} === {$before} + 1 && ! Alpine.\$data({$leaf}).isLoading", 12000);

    $page->script("() => {$leaf}.click()");
    waitForCondition($page, "() => {$count} === {$before} + 2 && ! Alpine.\$data({$leaf}).isLoading", 12000);

    expect($page->script("() => {$count}"))->toBe($before + 2);
});

test('a moved widget is saved with its new position', function (): void {
    $page = visit(route('dashboard'))
        ->assertRoute('dashboard')
        ->assertNoSmoke();

    $dashboard = "Alpine.\$data(document.querySelector('[x-data=\"dashboard()\"]'))";
    $count = "document.querySelectorAll('.grid-stack > .grid-stack-item').length";

    $page->script(<<<'JS'
        () => document.querySelector('button[x-on\\:click="editGridMode(true)"]').click()
    JS);
    $page->script("() => { {$dashboard}.selectWidget(Object.keys({$dashboard}.\$wire.availableWidgets)[0]); }");
    waitForCondition($page, "() => {$count} === 1 && ! {$dashboard}.isLoading", 12000);

    $page->script("() => {$dashboard}.grid.update({$dashboard}.grid.getGridItems()[0], { y: 2 })");
    $page->script("() => { {$dashboard}.save(); }");
    waitForCondition($page, "() => ! {$dashboard}.editGrid && ! {$dashboard}.isLoading", 12000);

    expect(
        Widget::query()
            ->where('widgetable_id', $this->user->getKey())
            ->where('dashboard_component', Dashboard::class)
            ->pluck('order_row')
            ->all()
    )->toBe([2]);
});

test('resetting a group to the default asks before deleting the own widgets', function (): void {
    $page = visit(route('dashboard'))
        ->assertRoute('dashboard')
        ->assertNoSmoke();

    $dashboard = "Alpine.\$data(document.querySelector('[x-data=\"dashboard()\"]'))";
    $count = "document.querySelectorAll('.grid-stack > .grid-stack-item').length";
    $ownWidgets = fn () => Widget::query()
        ->where('widgetable_id', $this->user->getKey())
        ->where('dashboard_component', Dashboard::class)
        ->count();

    $page->script(<<<'JS'
        () => document.querySelector('button[x-on\\:click="editGridMode(true)"]').click()
    JS);
    $page->script("() => { {$dashboard}.selectWidget(Object.keys({$dashboard}.\$wire.availableWidgets)[0]); }");
    waitForCondition($page, "() => {$count} === 1 && ! {$dashboard}.isLoading", 12000);
    $page->script("() => { {$dashboard}.save(); }");
    waitForCondition($page, "() => ! {$dashboard}.editGrid && ! {$dashboard}.isLoading", 12000);

    expect($ownWidgets())->toBe(1);

    $page->script(<<<'JS'
        () => document.querySelector('button[x-on\\:click="editGridMode(true)"]').click()
    JS);
    $page->script(<<<'JS'
        () => document.querySelector('button[wire\\:click="resetToRoleDashboard"]').click()
    JS);

    $page->assertSee('Do you really want to reset this group to the default?');

    expect($ownWidgets())->toBe(1);

    $page->script(<<<'JS'
        () => [...document.querySelectorAll('button')]
            .filter((button) => button.offsetParent !== null && button.innerText.trim() === 'Reset')
            .pop()
            .click()
    JS);
    waitForCondition($page, "() => ! {$dashboard}.editGrid && ! {$dashboard}.isLoading", 12000);

    expect($ownWidgets())->toBe(0);
});

test('applying a preset asks before replacing the own widgets', function (): void {
    Dashboard::registerPreset('finance', [
        ['component_name' => array_key_first(FluxErp\Facades\Widget::all()), 'group' => null],
    ]);

    $page = visit(route('dashboard'))
        ->assertRoute('dashboard')
        ->assertNoSmoke();

    $dashboard = "Alpine.\$data(document.querySelector('[x-data=\"dashboard()\"]'))";
    $count = "document.querySelectorAll('.grid-stack > .grid-stack-item').length";
    $ownWidgetIds = fn () => Widget::query()
        ->where('widgetable_id', $this->user->getKey())
        ->where('dashboard_component', Dashboard::class)
        ->pluck('id')
        ->all();

    $page->script(<<<'JS'
        () => document.querySelector('button[x-on\\:click="editGridMode(true)"]').click()
    JS);
    $page->script("() => { {$dashboard}.selectWidget(Object.keys({$dashboard}.\$wire.availableWidgets)[0]); }");
    waitForCondition($page, "() => {$count} === 1 && ! {$dashboard}.isLoading", 12000);
    $page->script("() => { {$dashboard}.save(); }");
    waitForCondition($page, "() => ! {$dashboard}.editGrid && ! {$dashboard}.isLoading", 12000);

    $before = $ownWidgetIds();
    expect($before)->toHaveCount(1);

    $page->script(<<<'JS'
        () => document.querySelector('button[x-on\\:click="editGridMode(true)"]').click()
    JS);
    $page->script(<<<'JS'
        () => document.querySelector('[wire\\:click^="applyPreset"]').click()
    JS);

    $page->assertSee('Do you really want to apply this preset?');
    $page->wait(1);

    expect($ownWidgetIds())->toBe($before);

    $page->script(<<<'JS'
        () => [...document.querySelectorAll('button')]
            .filter((button) => button.offsetParent !== null && button.innerText.trim() === 'Apply')
            .pop()
            .click()
    JS);
    waitForCondition($page, "() => ! {$dashboard}.editGrid && ! {$dashboard}.isLoading", 12000);

    expect($ownWidgetIds())
        ->toHaveCount(1)
        ->not->toBe($before);
});

test('cancelling the edit mode asks before discarding the changes', function (): void {
    $page = visit(route('dashboard'))
        ->assertRoute('dashboard')
        ->assertNoSmoke();

    $dashboard = "Alpine.\$data(document.querySelector('[x-data=\"dashboard()\"]'))";
    $count = "document.querySelectorAll('.grid-stack > .grid-stack-item').length";

    $page->script(<<<'JS'
        () => document.querySelector('button[x-on\\:click="editGridMode(true)"]').click()
    JS);
    $page->script("() => { {$dashboard}.selectWidget(Object.keys({$dashboard}.\$wire.availableWidgets)[0]); }");
    waitForCondition($page, "() => {$count} === 1 && ! {$dashboard}.isLoading", 12000);

    $page->script(<<<'JS'
        () => [...document.querySelectorAll('button')]
            .find((button) => button.offsetParent !== null
                && button.hasAttribute('wire:flux-confirm.type.error')
                && button.innerText.trim() === 'Cancel')
            .click()
    JS);

    $page->assertSee('Do you really want to discard the changes?');
    $page->wait(1);

    expect($page->script("() => {$count}"))->toBe(1);

    $page->script(<<<'JS'
        () => [...document.querySelectorAll('button')]
            .filter((button) => button.offsetParent !== null && button.innerText.trim() === 'Discard')
            .pop()
            .click()
    JS);
    waitForCondition($page, "() => {$count} === 0 && ! {$dashboard}.editGrid && ! {$dashboard}.isLoading", 12000);
});
