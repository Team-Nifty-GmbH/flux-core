<?php

use Illuminate\Support\Str;

function confirmButtonsOf(string $view): Illuminate\Support\Collection
{
    return Str::of(file_get_contents(__DIR__ . '/../../../resources/views/' . $view))
        ->explode('<x-button')
        ->skip(1)
        ->map(fn (string $button) => Str::before($button, '/>'));
}

test('the confirm dialog sits on the element that carries wire:click', function (string $view, string $call): void {
    $button = confirmButtonsOf($view)
        ->first(fn (string $button) => str_contains($button, 'wire:click="' . $call));

    expect($button)->not->toBeNull()
        ->and($button)->toContain('wire:flux-confirm');
})->with([
    ['vendor/passkeys/livewire/passkeys.blade.php', 'deletePasskey('],
    ['components/absence-request/approval.blade.php', 'revoke()'],
]);
