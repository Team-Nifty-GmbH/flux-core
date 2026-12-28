<?php

use FluxErp\Livewire\Settings\FailedJobs;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(FailedJobs::class)
        ->assertOk();
});

test('exception lines are bound as text', function (): void {
    Livewire::test(FailedJobs::class)
        ->assertOk()
        ->assertSeeHtml('<span x-text="line"></span>')
        ->assertDontSeeHtml('x-html="line"');
});
