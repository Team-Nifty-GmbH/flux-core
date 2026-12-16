<?php

use FluxErp\Actions\Printing;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use Illuminate\Http\UploadedFile;

beforeEach(function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);

    $orderType = OrderType::factory()->create([
        'print_layouts' => ['invoice'],
        'order_type_enum' => OrderTypeEnum::Order,
    ]);

    $paymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create();

    $this->order = Order::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => Language::factory()->create()->getKey(),
        'order_type_id' => $orderType->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create(['is_default' => true])->getKey(),
        'address_invoice_id' => $address->getKey(),
        'address_delivery_id' => $address->getKey(),
        'is_locked' => false,
    ]);

    $this->createBankConnection = function (array $attributes): BankConnection {
        $bankConnection = BankConnection::factory()->create($attributes);
        $bankConnection->tenants()->attach($this->dbTenant->getKey());

        return $bankConnection;
    };

    $this->renderInvoice = fn (): string => Printing::make([
        'model_type' => $this->order->getMorphClass(),
        'model_id' => $this->order->getKey(),
        'view' => 'invoice',
        'preview' => false,
        'html' => true,
    ])
        ->validate()
        ->execute()
        ->toHtml();
});

test('the footer prints only bank connections marked for documents in their order', function (): void {
    $this->withoutVite();

    ($this->createBankConnection)([
        'iban' => 'DE00000000000000000001',
        'is_shown_on_documents' => false,
    ]);
    ($this->createBankConnection)([
        'iban' => 'DE00000000000000000002',
        'is_shown_on_documents' => true,
        'order_column' => 2,
    ]);
    ($this->createBankConnection)([
        'iban' => 'DE00000000000000000003',
        'is_shown_on_documents' => true,
        'order_column' => 1,
    ]);

    $html = ($this->renderInvoice)();

    expect($html)->not->toContain('DE00000000000000000001')
        ->and($html)->toContain('DE00000000000000000002')
        ->and(strpos($html, 'DE00000000000000000003'))
        ->toBeLessThan(strpos($html, 'DE00000000000000000002'));
});

test('a small logo does not cut the marked bank connections short', function (): void {
    $this->withoutVite();

    config(['media-library.queue_conversions_by_default' => false]);
    $this->dbTenant->addMedia(UploadedFile::fake()->image('logo-small.png'))
        ->toMediaCollection('logo_small');

    ($this->createBankConnection)([
        'iban' => 'DE00000000000000000004',
        'is_shown_on_documents' => true,
        'order_column' => 1,
    ]);
    ($this->createBankConnection)([
        'iban' => 'DE00000000000000000005',
        'is_shown_on_documents' => true,
        'order_column' => 2,
    ]);

    $html = ($this->renderInvoice)();

    expect($html)->toContain('DE00000000000000000004')
        ->and($html)->toContain('DE00000000000000000005');
});
