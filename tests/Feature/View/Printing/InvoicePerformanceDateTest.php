<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\View\Printing\Order\FinalInvoice;
use FluxErp\View\Printing\Order\Invoice;

beforeEach(function (): void {
    $contact = Contact::factory()->create();
    $this->order = Order::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'address_invoice_id' => Address::factory()->create(['contact_id' => $contact->getKey()])->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => (Language::query()->where('language_code', 'de')->first()
            ?? Language::factory()->create(['language_code' => 'de']))
            ->getKey(),
        'order_type_id' => OrderType::factory()->create()->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create(['is_net' => true])->getKey(),
        'invoice_date' => '2026-03-10',
        'system_delivery_date' => null,
        'system_delivery_date_end' => null,
    ]);

    $this->performanceDate = function (string $view): string {
        $html = app($view, ['order' => $this->order->refresh()])->renderAndHydrate()->toHtml();

        expect(preg_match(
            '/' . preg_quote(__('Performance Date'), '/') . ':\s*<\/td>\s*<td[^>]*>(.*?)<\/td>/s',
            $html,
            $matches
        ))->toBe(1);

        return trim(preg_replace('/\s+/', ' ', $matches[1]));
    };

    $this->travelTo('2026-05-20 12:00:00');
});

test('an invoice without a delivery date shows its invoice date, not the day it is printed', function (string $view): void {
    expect(($this->performanceDate)($view))->toBe('10.03.2026');
})->with([Invoice::class, FinalInvoice::class]);

test('the delivery date goes before the invoice date', function (string $view): void {
    $this->order->update(['system_delivery_date' => '2026-02-01', 'system_delivery_date_end' => '2026-02-28']);

    expect(($this->performanceDate)($view))->toBe('01.02.2026 - 28.02.2026');
})->with([Invoice::class, FinalInvoice::class]);

test('an invoice with only an end of the delivery shows its invoice date', function (string $view): void {
    $this->order->update(['system_delivery_date_end' => '2026-02-28']);

    expect(($this->performanceDate)($view))->toBe('10.03.2026');
})->with([Invoice::class, FinalInvoice::class]);
