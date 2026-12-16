<?php

use FluxErp\Actions\Printing;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;

beforeEach(function (): void {
    $this->withoutVite();
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $paymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['is_default' => false]);

    $this->order = Order::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'contact_id' => $contact->getKey(),
        'order_type_id' => OrderType::factory()->create([
            'print_layouts' => ['offer', 'order-confirmation', 'invoice'],
            'order_type_enum' => OrderTypeEnum::Order,
        ])->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create(['is_default' => true, 'iso' => 'EUR'])->getKey(),
        'address_invoice_id' => $address->getKey(),
        'address_delivery_id' => $address->getKey(),
        'is_locked' => false,
    ]);

    $this->print = fn (string $view): string => Printing::make([
        'model_type' => $this->order->getMorphClass(),
        'model_id' => $this->order->getKey(),
        'view' => $view,
        'preview' => false,
        'html' => true,
    ])->validate()->execute()->toHtml();
});

test('offer and order confirmation carry the terms of the tenant, the invoice does not', function (): void {
    $this->dbTenant->forceFill(['terms_and_conditions' => '<p>Cancellation is free up to 30 days before.</p>'])->save();

    expect(($this->print)('offer'))->toContain('<p>Cancellation is free up to 30 days before.</p>')
        ->and(($this->print)('order-confirmation'))->toContain('<p>Cancellation is free up to 30 days before.</p>')
        ->and(($this->print)('invoice'))->not->toContain('Cancellation is free up to 30 days before.');
});

test('a tenant without terms or with an empty editor prints no terms page', function (?string $terms): void {
    $this->dbTenant->forceFill(['terms_and_conditions' => $terms])->save();

    expect(($this->print)('offer'))->not->toContain('page-break-before: always');
})->with([null, '<p><br></p>']);
