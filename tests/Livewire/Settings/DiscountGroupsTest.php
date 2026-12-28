<?php

use FluxErp\Livewire\Settings\DiscountGroups;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(DiscountGroups::class)
        ->assertOk();
});

test('the discount table header renders its cells without an unknown wrapper element', function (): void {
    Livewire::test(DiscountGroups::class)
        ->assertDontSeeHtml('<table.row')
        ->assertSeeHtml('<th class="text-left">' . __('Discount') . '</th>');
});
