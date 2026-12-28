<?php

use FluxErp\Actions\PurchaseInvoice\CreatePurchaseInvoice;
use FluxErp\Actions\PurchaseInvoice\UpdatePurchaseInvoice;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Livewire\DataTables\PurchaseInvoiceList;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Media;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Permission;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\User;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(PurchaseInvoiceList::class)
        ->assertOk();
});

test('mounts with default order_id is null filter', function (): void {
    $component = Livewire::test(PurchaseInvoiceList::class);

    $userFilters = $component->get('userFilters');

    expect($userFilters)->toBe([
        [
            [
                'column' => 'order_id',
                'operator' => 'is null',
                'value' => null,
            ],
        ],
    ]);
});

test('augmentItemArray sets url from media', function (): void {
    $purchaseInvoice = PurchaseInvoice::factory()->create();

    $media = $purchaseInvoice
        ->addMedia(
            UploadedFile::fake()->image('invoice.jpg')
        )
        ->toMediaCollection('purchase_invoice');

    $purchaseInvoice->load('media');

    $component = new PurchaseInvoiceList();
    $method = new ReflectionMethod($component, 'augmentItemArray');

    $itemArray = [];
    $method->invokeArgs($component, [&$itemArray, $purchaseInvoice]);

    expect($itemArray)->toHaveKey('url')
        ->and($itemArray['url'])->toBeString()
        ->and($itemArray['url'])->not->toBeEmpty()
        ->and($itemArray)->toHaveKey('media.file_name')
        ->and($itemArray['media.file_name'])->toBe('invoice.jpg');
});

test('url column is always present after loadData', function (): void {
    $component = Livewire::test(PurchaseInvoiceList::class)
        ->call('loadData');

    expect($component->get('enabledCols'))->toContain('url');
});

test('edit with null resets form and opens modal', function (): void {
    Livewire::test(PurchaseInvoiceList::class)
        ->call('edit', null)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('purchaseInvoiceForm.id', null)
        ->assertSet('purchaseInvoiceForm.invoice_number', null)
        ->assertSet('purchaseInvoiceForm.contact_id', null)
        ->assertOpensModal('edit-purchase-invoice-modal');
});

test('finishing reports a position without vat rate on that position', function (): void {
    $purchaseInvoice = PurchaseInvoice::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'contact_id' => Contact::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create(['is_default' => true])->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create(['requires_manual_transfer' => false])
            ->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Purchase, 'is_active' => true])
            ->getKey(),
        'invoice_number' => 'RE-4711',
        'invoice_date' => '2026-10-01',
        'total_gross_price' => 300,
        'is_net' => true,
        'order_id' => null,
    ]);
    $purchaseInvoice
        ->addMedia(UploadedFile::fake()->image('invoice.jpg'))
        ->toMediaCollection('purchase_invoice');
    $purchaseInvoice->purchaseInvoicePositions()->create([
        'name' => 'Anzahl',
        'amount' => 6,
        'unit_price' => 50,
        'total_price' => 300,
        'vat_rate_id' => null,
    ]);

    Livewire::test(PurchaseInvoiceList::class)
        ->call('edit', $purchaseInvoice->getKey())
        ->call('finish')
        ->assertReturned(false)
        ->assertHasErrors('purchaseInvoiceForm.purchase_invoice_positions.0.vat_rate_id');

    expect($purchaseInvoice->refresh()->order_id)->toBeNull();
});

test('the uploaded file of the media form is set only by an upload', function (): void {
    $component = Livewire::test(PurchaseInvoiceList::class)
        ->set('mediaForm.file', [UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf')]);

    $uploaded = $component->get('mediaForm.uploadedFile');

    expect($uploaded)->toHaveCount(1)
        ->and($uploaded[0])->toBeInstanceOf(TemporaryUploadedFile::class)
        ->and($uploaded[0]->getClientOriginalName())->toBe('invoice.pdf');

    $component->set('mediaForm.uploadedFile', ['/etc/hosts']);
})->throws(CannotUpdateLockedPropertyException::class);

test('renders the foreign bank account fields', function (): void {
    Livewire::test(PurchaseInvoiceList::class)
        ->assertSee('purchaseInvoiceForm.account_number', false)
        ->assertSee('purchaseInvoiceForm.bank_code', false)
        ->assertSee('purchaseInvoiceForm.bank_country_id', false)
        ->assertSee(__('Account number'))
        ->assertSee(__('Routing number'));
});

test('saving an account number without bank code, country and bic fails', function (): void {
    $purchaseInvoice = PurchaseInvoice::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'contact_id' => Contact::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create(['is_default' => true])->getKey(),
        'order_id' => null,
    ]);
    $purchaseInvoice
        ->addMedia(UploadedFile::fake()->image('invoice.jpg'))
        ->toMediaCollection('purchase_invoice');

    Livewire::test(PurchaseInvoiceList::class)
        ->call('edit', $purchaseInvoice->getKey())
        ->set('purchaseInvoiceForm.account_number', '123456789')
        ->call('save')
        ->assertReturned(false)
        ->assertHasErrors([
            'purchaseInvoiceForm.bank_code',
            'purchaseInvoiceForm.bank_country_id',
            'purchaseInvoiceForm.bic',
        ]);

    expect($purchaseInvoice->refresh()->account_number)->toBeNull();
});

test('selecting a contact takes the account data of its bank connection and resets it on switch', function (): void {
    $country = Country::factory()->create([
        'language_id' => $this->defaultLanguage->getKey(),
        'currency_id' => Currency::default()->getKey(),
    ]);
    $accountContact = Contact::factory()->create();
    ContactBankConnection::factory()->create([
        'contact_id' => $accountContact->getKey(),
        'iban' => null,
        'account_number' => '123456789',
        'bank_code' => '021000021',
        'bank_country_id' => $country->getKey(),
        'bic' => 'CHASUS33',
    ]);
    $ibanContact = Contact::factory()->create();
    ContactBankConnection::factory()->create([
        'contact_id' => $ibanContact->getKey(),
        'iban' => 'AT611904300234573201',
        'account_number' => null,
        'bank_code' => null,
        'bank_country_id' => null,
    ]);

    Livewire::test(PurchaseInvoiceList::class)
        ->call('fillFromSelectedContact', $accountContact->getKey())
        ->assertSet('purchaseInvoiceForm.iban', null)
        ->assertSet('purchaseInvoiceForm.account_number', '123456789')
        ->assertSet('purchaseInvoiceForm.bank_code', '021000021')
        ->assertSet('purchaseInvoiceForm.bank_country_id', $country->getKey())
        ->call('fillFromSelectedContact', $ibanContact->getKey())
        ->assertSet('purchaseInvoiceForm.iban', 'AT611904300234573201')
        ->assertSet('purchaseInvoiceForm.account_number', null)
        ->assertSet('purchaseInvoiceForm.bank_code', null)
        ->assertSet('purchaseInvoiceForm.bank_country_id', null);
});

test('only active purchase order types can be chosen', function (): void {
    $active = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Purchase,
        'is_active' => true,
    ]);
    $inactive = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Purchase,
        'is_active' => false,
    ]);
    $sales = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);

    $orderTypeIds = data_get(
        Livewire::test(PurchaseInvoiceList::class)->viewData('orderTypes'),
        '*.id'
    );

    expect($orderTypeIds)->toContain($active->getKey())
        ->and($orderTypeIds)->not->toContain($inactive->getKey())
        ->and($orderTypeIds)->not->toContain($sales->getKey());
});

test('a bulk upload reports a file that is too big and keeps uploading the others', function (): void {
    config(['media-library.max_file_size' => 50 * 1024]);

    $component = Livewire::test(PurchaseInvoiceList::class)
        ->set('files', [
            UploadedFile::fake()->createWithContent('small.pdf', "%PDF-1.4\nsmall\n%%EOF"),
            UploadedFile::fake()->createWithContent('huge.pdf', "%PDF-1.4\n" . str_repeat('x', 60 * 1024) . "\n%%EOF"),
        ]);

    $component
        ->call(
            'processBulkUpload',
            array_map(fn (TemporaryUploadedFile $file): string => $file->getFilename(), $component->get('files'))
        )
        ->assertReturned(true)
        ->assertHasErrors('media');

    expect($component->errors()->first('media'))->toBe('The file huge.pdf exceeds the maximum upload size of 50 KB.')
        ->and(Media::query()->where('collection_name', 'purchase_invoice')->pluck('file_name')->all())
        ->toBe(['small.pdf']);
});

function finishablePurchaseInvoice(): PurchaseInvoice
{
    $tenant = test()->dbTenant;

    $purchaseInvoice = PurchaseInvoice::factory()->create([
        'tenant_id' => $tenant->getKey(),
        'contact_id' => Contact::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create(['is_default' => true])->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached($tenant, relationship: 'tenants')
            ->create(['requires_manual_transfer' => false])
            ->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Purchase, 'is_active' => true])
            ->getKey(),
        'invoice_number' => 'INV-1001',
        'invoice_date' => '2026-10-01',
        'total_gross_price' => 100,
        'is_net' => true,
        'order_id' => null,
    ]);
    $purchaseInvoice
        ->addMedia(UploadedFile::fake()->image('invoice.jpg'))
        ->toMediaCollection('purchase_invoice');

    return $purchaseInvoice;
}

test('a corrected field loses its error when finishing fails for another reason', function (): void {
    $purchaseInvoice = finishablePurchaseInvoice();

    $component = Livewire::test(PurchaseInvoiceList::class)
        ->call('edit', $purchaseInvoice->getKey())
        ->set('purchaseInvoiceForm.system_delivery_date', '2026-09-03')
        ->set('purchaseInvoiceForm.system_delivery_date_end', '2026-09-01')
        ->call('finish')
        ->assertReturned(false)
        ->assertHasErrors('purchaseInvoiceForm.system_delivery_date_end');

    $purchaseInvoice->forceDelete();

    $component
        ->set('purchaseInvoiceForm.system_delivery_date_end', '2026-09-03')
        ->call('finish')
        ->assertReturned(false)
        ->assertHasErrors('purchaseInvoiceForm.id')
        ->assertHasNoErrors('purchaseInvoiceForm.system_delivery_date_end');
});

test('an error on a locked field is left to the browser toast', function (): void {
    $purchaseInvoice = finishablePurchaseInvoice();

    $component = Livewire::test(PurchaseInvoiceList::class)
        ->call('edit', $purchaseInvoice->getKey());

    $purchaseInvoice->forceDelete();

    $component
        ->call('finish')
        ->assertReturned(false)
        ->assertHasErrors('purchaseInvoiceForm.id')
        ->assertNotDispatched('ts-ui:toast');
});

test('an error on a field with input is not shown as toast', function (): void {
    $purchaseInvoice = finishablePurchaseInvoice();

    Livewire::test(PurchaseInvoiceList::class)
        ->call('edit', $purchaseInvoice->getKey())
        ->set('purchaseInvoiceForm.system_delivery_date', '2026-09-03')
        ->set('purchaseInvoiceForm.system_delivery_date_end', '2026-09-01')
        ->call('finish')
        ->assertHasErrors('purchaseInvoiceForm.system_delivery_date_end')
        ->assertNotDispatched('ts-ui:toast');
});

test('a positions sum that differs from the invoice total is named and not only coloured', function (): void {
    Livewire::test(PurchaseInvoiceList::class)
        ->assertSee('Differs from the invoice total');
});

test('selecting a lay out user fills the bank data of that user', function (): void {
    $user = User::factory()->create([
        'is_active' => true,
        'language_id' => $this->user->language_id,
        'account_holder' => 'Jane Doe',
        'bank_name' => 'Example Bank',
        'bic' => 'COBADEFFXXX',
        'iban' => 'DE89370400440532013000',
    ]);

    Livewire::test(PurchaseInvoiceList::class)
        ->assertSeeHtml('$wire.fillFromLayOutUser(')
        ->assertSeeHtml('x-on:remove="$wire.fillFromLayOutUser()"')
        ->set('purchaseInvoiceForm.account_number', '123456789')
        ->set('purchaseInvoiceForm.bank_code', '021000021')
        ->call('fillFromLayOutUser', $user->getKey())
        ->assertSet('purchaseInvoiceForm.account_number', null)
        ->assertSet('purchaseInvoiceForm.bank_code', null)
        ->assertSet('purchaseInvoiceForm.bank_country_id', null)
        ->assertSet('purchaseInvoiceForm.account_holder', 'Jane Doe')
        ->assertSet('purchaseInvoiceForm.bank_name', 'Example Bank')
        ->assertSet('purchaseInvoiceForm.bic', 'COBADEFFXXX')
        ->assertSet('purchaseInvoiceForm.iban', 'DE89370400440532013000')
        ->call('fillFromLayOutUser')
        ->assertSet('purchaseInvoiceForm.account_holder', null)
        ->assertSet('purchaseInvoiceForm.bank_name', null)
        ->assertSet('purchaseInvoiceForm.bic', null)
        ->assertSet('purchaseInvoiceForm.iban', null);
});

test('an inactive or unknown lay out user clears the bank data', function (): void {
    $user = User::factory()->create([
        'is_active' => false,
        'language_id' => $this->user->language_id,
        'iban' => 'DE89370400440532013000',
    ]);

    Livewire::test(PurchaseInvoiceList::class)
        ->set('purchaseInvoiceForm.iban', 'DE02120300000000202051')
        ->call('fillFromLayOutUser', $user->getKey())
        ->assertSet('purchaseInvoiceForm.iban', null)
        ->set('purchaseInvoiceForm.iban', 'DE02120300000000202051')
        ->call('fillFromLayOutUser', $user->getKey() + 1000)
        ->assertSet('purchaseInvoiceForm.iban', null);
});

test('the bank data of a lay out user stays empty without the permission to edit purchase invoices', function (): void {
    foreach ([CreatePurchaseInvoice::class, UpdatePurchaseInvoice::class] as $action) {
        Permission::findOrCreate('action.' . $action::name(), 'web');
    }

    $this->user->update(['iban' => 'DE89370400440532013000']);

    $component = Livewire::test(PurchaseInvoiceList::class)
        ->call('fillFromLayOutUser', $this->user->getKey())
        ->assertSet('purchaseInvoiceForm.iban', null);

    $this->user->givePermissionTo('action.' . UpdatePurchaseInvoice::name());

    $component->call('fillFromLayOutUser', $this->user->getKey())
        ->assertSet('purchaseInvoiceForm.iban', 'DE89370400440532013000');
});
