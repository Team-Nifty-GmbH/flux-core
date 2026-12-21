<?php

use FluxErp\Actions\PurchaseInvoice\DeletePurchaseInvoice;
use FluxErp\Actions\PurchaseInvoice\UpdatePurchaseInvoice;
use FluxErp\Models\PurchaseInvoice;

test('update purchase invoice', function (): void {
    $pi = PurchaseInvoice::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    $updated = UpdatePurchaseInvoice::make([
        'id' => $pi->getKey(),
        'invoice_number' => 'PI-2026-001',
    ])->validate()->execute();

    expect($updated->invoice_number)->toBe('PI-2026-001');
});

test('delete purchase invoice', function (): void {
    $pi = PurchaseInvoice::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    $result = DeletePurchaseInvoice::make(['id' => $pi->getKey()])
        ->validate()->execute();

    expect($result)->toBeTrue();
});

test('create purchase invoice refuses a file its collection does not accept and writes nothing', function (string $content, string $fileName): void {
    $media = FluxErp\Models\Communication::factory()->create()
        ->addMediaFromString($content)
        ->usingFileName($fileName)
        ->toMediaCollection('attachments');

    expect(fn () => FluxErp\Actions\PurchaseInvoice\CreatePurchaseInvoice::make([
        'tenant_id' => $this->dbTenant->getKey(),
        'media' => ['id' => $media->getKey()],
    ])
        ->validate()
        ->execute()
    )->toThrow(Illuminate\Validation\ValidationException::class, 'Media is not a valid file');

    expect(PurchaseInvoice::withTrashed()->exists())->toBeFalse();
})->with([
    'empty file' => ['', 'invoice.pdf'],
    'plain text' => ['just some text', 'notes.txt'],
]);
