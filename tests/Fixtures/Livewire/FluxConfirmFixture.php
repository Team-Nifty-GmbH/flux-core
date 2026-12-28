<?php

namespace FluxErp\Tests\Fixtures\Livewire;

use Livewire\Component;

class FluxConfirmFixture extends Component
{
    public int $deleted = 0;

    public function render(): string
    {
        return <<<'BLADE'
            <div data-testid="flux-confirm-fixture" x-data>
                <span data-testid="deleted">{{ $deleted }}</span>
                <button type="button" data-testid="alpine" x-on:click="$wire.delete()" wire:flux-confirm.type.error="Delete with Alpine?">Alpine</button>
                <button type="button" data-testid="livewire" wire:click="delete()" wire:flux-confirm.type.error="Delete with Livewire?">Livewire</button>
            </div>
        BLADE;
    }

    public function delete(): void
    {
        $this->deleted++;
    }
}
