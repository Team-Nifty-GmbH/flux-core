<?php

use FluxErp\Tests\Fixtures\Livewire\WireNavigationFixture;

test('internal links get wire:navigate unless they opt out with data-no-navigate', function (): void {
    $page = visitLivewire(WireNavigationFixture::class)
        ->assertNoSmoke();

    expect($page->script('() => document.getElementById("internal-link").hasAttribute("wire:navigate")'))
        ->toBeTrue()
        ->and($page->script('() => document.getElementById("opt-out-link").hasAttribute("wire:navigate")'))
        ->toBeFalse();
});
