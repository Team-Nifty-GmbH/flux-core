<?php

use FluxErp\Livewire\Address\Communication;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Communication::class)
        ->assertOk();
});

test('renders the print layouts of the preview modal after opening it', function (): void {
    $communication = FluxErp\Models\Communication::factory()->create();

    Livewire::actingAs($this->user)
        ->test(Communication::class)
        ->call('createPreview', $communication->getKey())
        ->call('$refresh')
        ->assertOk()
        ->assertSeeHtml('wire:model="selectedPrintLayouts.print"')
        ->assertSeeHtml('value="communication"')
        ->assertDontSeeHtml('selectedPrintLayouts.print.communication');
});
