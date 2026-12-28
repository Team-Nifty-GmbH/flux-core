<?php

use FluxErp\Actions\PurchaseInvoice\DeletePurchaseInvoice;
use FluxErp\Actions\PurchaseInvoice\UpdatePurchaseInvoice;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\PurchaseInvoice;

beforeEach(function (): void {
    $this->au = Country::query()->where('iso_alpha2', 'AU')->first()
        ?? Country::factory()->create([
            'iso_alpha2' => 'AU',
            'language_id' => $this->defaultLanguage->getKey(),
            'currency_id' => Currency::factory(),
        ]);
});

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

test('update purchase invoice stores a foreign bank account', function (): void {
    $pi = PurchaseInvoice::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    $updated = UpdatePurchaseInvoice::make([
        'id' => $pi->getKey(),
        'iban' => null,
        'account_number' => '12 345 678',
        'bank_code' => '062-000',
        'bank_country_id' => $this->au->getKey(),
        'bic' => 'CTBAAU2S',
    ])->validate()->execute();

    expect($updated)
        ->account_number->toBe('12345678')
        ->bank_code->toBe('062000')
        ->bank_country_id->toBe($this->au->getKey());
});

test('update purchase invoice validates the bank code against the stored country', function (): void {
    $pi = PurchaseInvoice::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'account_number' => '12345678',
        'bank_code' => '062000',
        'bank_country_id' => $this->au->getKey(),
        'bic' => 'CTBAAU2S',
    ]);

    UpdatePurchaseInvoice::assertValidationErrors([
        'id' => $pi->getKey(),
        'bank_code' => '0620001',
    ], 'bank_code');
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

test('create purchase invoice from a media on a disk without local paths', function (): void {
    useRemoteMediaDisk();
    $content = '<?xml version="1.0"?><invoice />';
    $media = FluxErp\Models\Contact::factory()->create()
        ->addMediaFromString($content)
        ->usingFileName('invoice.xml')
        ->toMediaCollection('test');

    $purchaseInvoice = FluxErp\Actions\PurchaseInvoice\CreatePurchaseInvoice::make([
        'tenant_id' => $this->dbTenant->getKey(),
        'media' => ['id' => $media->getKey()],
    ])
        ->validate()
        ->execute();

    expect($media->disk)->toBe('remote')
        ->and($purchaseInvoice->hash)->toBe(md5($content))
        ->and(stream_get_contents($purchaseInvoice->media()->first()->stream()))->toBe($content);
});

test('create purchase invoice refuses a media whose file is missing', function (): void {
    useRemoteMediaDisk();
    $media = FluxErp\Models\Contact::factory()->create()
        ->addMediaFromString('<?xml version="1.0"?><invoice />')
        ->usingFileName('invoice.xml')
        ->toMediaCollection('test');
    Illuminate\Support\Facades\Storage::disk('remote')->delete($media->getPathRelativeToRoot());

    expect(fn () => FluxErp\Actions\PurchaseInvoice\CreatePurchaseInvoice::make([
        'tenant_id' => $this->dbTenant->getKey(),
        'media' => ['id' => $media->getKey()],
    ])->validate())
        ->toThrow(Illuminate\Validation\ValidationException::class, 'Media is not a valid file');

    expect(PurchaseInvoice::withTrashed()->exists())->toBeFalse();
});
