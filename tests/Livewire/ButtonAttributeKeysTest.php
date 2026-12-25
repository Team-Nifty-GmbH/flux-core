<?php

use FluxErp\Livewire\Accounting\FixedAssets;
use FluxErp\Livewire\Contact\Addresses;
use FluxErp\Livewire\Order\OrderList;
use FluxErp\Livewire\Settings\Permissions;
use FluxErp\Livewire\Settings\Users;
use function Livewire\invade;

test('buttons pass every attribute by name', function (string $component, string $method): void {
    $buttons = invade(app($component))->{$method}();

    expect($buttons)->not->toBeEmpty();

    foreach ($buttons as $button) {
        expect(array_filter(array_keys($button->attributes ?? []), 'is_int'))->toBeEmpty();
    }
})->with([
    [Addresses::class, 'getTabs'],
    [FixedAssets::class, 'getRowActions'],
    [OrderList::class, 'getSelectedActions'],
    [Permissions::class, 'getRowActions'],
    [Users::class, 'getRowActions'],
]);
