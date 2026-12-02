<?php

use FluxErp\Actions\ActionManager;
use FluxErp\Actions\PurchaseInvoice\CreatePurchaseInvoice;
use FluxErp\Contracts\HandlesSharedFiles;
use FluxErp\Models\Currency;
use FluxErp\Models\PurchaseInvoice;
use Illuminate\Http\UploadedFile;

test('is discoverable through the action manager as a shared file handler', function (): void {
    $sharedFileActions = app(ActionManager::class)
        ->all()
        ->pluck('class')
        ->filter(fn (string $action): bool => is_a($action, HandlesSharedFiles::class, true));

    expect($sharedFileActions)->toContain(CreatePurchaseInvoice::class);
});

test('accepts invoice mime types only', function (): void {
    expect(CreatePurchaseInvoice::accepts('application/pdf'))->toBeTrue()
        ->and(CreatePurchaseInvoice::accepts('image/jpeg'))->toBeTrue()
        ->and(CreatePurchaseInvoice::accepts('application/xml'))->toBeTrue()
        ->and(CreatePurchaseInvoice::accepts('video/mp4'))->toBeFalse()
        ->and(CreatePurchaseInvoice::accepts(null))->toBeFalse();
});

test('a purchase invoice created from a shared file gets the default currency', function (): void {
    CreatePurchaseInvoice::make([])->handleSharedFiles([
        UploadedFile::fake()->image('invoice.jpeg', 10, 10),
    ]);

    expect(resolve_static(PurchaseInvoice::class, 'query')->sole()->currency_id)
        ->not->toBeNull()
        ->toBe(Currency::default()->getKey());
});
