<?php

use FluxErp\Actions\Printing;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\View\Printing\PrintableView;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;

function renderPrintView(Model $model, string $view, bool $html): mixed
{
    return Printing::make([
        'model_type' => $model->getMorphClass(),
        'model_id' => $model->getKey(),
        'view' => $view,
        'preview' => false,
        'html' => $html,
    ])
        ->validate()
        ->execute();
}

beforeEach(function (): void {
    $this->withoutVite();

    $language = Language::factory()->create();
    $currency = Currency::factory()->create(['is_default' => true]);

    $this->address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'country_id' => Country::factory()->create([
            'language_id' => $language->getKey(),
            'currency_id' => $currency->getKey(),
        ])->getKey(),
        'language_id' => $language->getKey(),
        'company' => 'Gesellschaft für nachhaltige Naturreisen und Expeditionen mbH & Co. KG',
        'addition' => 'Abteilung Einkauf und Öffentlichkeitsarbeit, 3. Stock',
        'firstname' => 'Maximiliane Alexandra',
        'lastname' => 'Freifrau von Hohenstein-Waldburg',
        'street' => 'Bürgermeister-Doktor-Hieronymus-Schmidhuber-Straße 123a',
        'zip' => '87448',
        'city' => 'Waltenhofen im Allgäu OT Martinszell',
    ]);

    $this->order = Order::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => $language->getKey(),
        'order_type_id' => OrderType::factory()->create([
            'print_layouts' => ['invoice'],
            'order_type_enum' => OrderTypeEnum::Order,
        ])->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
            ->create(['is_default' => false])
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => $currency->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'address_delivery_id' => $this->address->getKey(),
        'is_locked' => false,
    ]);
});

test('address label is exactly one page', function (array $attributes, bool $hasLogo): void {
    $this->address->update($attributes);

    if ($hasLogo) {
        $this->dbTenant
            ->addMedia(UploadedFile::fake()->image('logo.png', 200, 200))
            ->toMediaCollection('logo_small');
    }

    $label = renderPrintView($this->address->refresh(), 'address-label', false);

    expect($label)->toBeInstanceOf(PrintableView::class)
        ->and($label->pdf->getCanvas()->get_page_count())->toBe(1);
})
    ->with([
        'long company and address' => [[]],
        'usual company address' => [[
            'company' => 'Müller & Söhne GmbH',
            'addition' => 'Hinterhaus',
            'firstname' => 'Herbert',
            'lastname' => 'Weber',
            'street' => 'Hauptstraße 9',
            'zip' => '82194',
            'city' => 'Gröbenzell',
        ]],
        'one long word' => [['company' => str_repeat('W', 70)]],
    ])
    ->with(['without logo' => false, 'with logo' => true]);

test('only documents with a footer reserve space for it', function (): void {
    $reservedSpace = '/@media print\s*\{\s*body\s*\{\s*margin-bottom:\s*30px;/';

    expect(renderPrintView($this->order, 'invoice', true)->toHtml())
        ->toMatch($reservedSpace)
        ->toContain('<footer')
        ->and(renderPrintView($this->address, 'address-label', true)->toHtml())
        ->not->toMatch($reservedSpace)
        ->not->toContain('<footer');
});
