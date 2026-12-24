<?php

use Illuminate\Support\Str;

test('every iframe of the view has a title', function (string $view): void {
    $iframes = Str::of(file_get_contents(__DIR__ . '/../../../resources/views/' . $view))
        ->explode('<iframe')
        ->skip(1)
        ->map(fn (string $iframe) => Str::before($iframe, '</iframe>'));

    expect($iframes)->not->toBeEmpty()
        ->each->toContain('title="');
})->with([
    'livewire/create-documents-modal.blade.php',
    'livewire/accounting/payment-reminder-run.blade.php',
    'livewire/accounting/purchase-invoice-list/include-before.blade.php',
    'livewire/order/purchase.blade.php',
    'livewire/mail/mail.blade.php',
    'layouts/app.blade.php',
]);
