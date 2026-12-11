<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;

beforeEach(function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $orderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
        'is_hidden' => false,
    ]);
    $paymentType = PaymentType::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();
    $priceList = PriceList::factory()->create();
    $currency = Currency::factory()->create();

    Order::factory()->count(15)->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => $priceList->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $currency->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
    ]);
});

test('the filter row travels below the labels while the page scrolls', function (): void {
    $page = waitForDataTable(
        visit(route('orders.orders'))
            ->assertRoute('orders.orders')
            ->assertNoSmoke()
    );

    $result = $page->script(<<<'JS'
        async () => {
            const table = document.querySelector('[tall-datatable] table');
            const wait = (ms) => new Promise((r) => setTimeout(r, ms));

            table.querySelectorAll('tbody tr').forEach((tr) => tr.style.height = '150px');
            await wait(500);

            const head = table.querySelector('thead');
            const top = head.getBoundingClientRect().top + window.scrollY;

            window.scrollTo({ behavior: 'instant', top: top + 600 });
            await wait(500);

            const labels = head.rows[0].getBoundingClientRect();
            const filters = head.rows[1].getBoundingClientRect();

            return {
                filterRows: head.rows.length - 1,
                labelsBottom: labels.bottom,
                filtersTop: filters.top,
                filtersBottom: filters.bottom,
                viewport: window.innerHeight,
            };
        }
    JS);

    $data = is_array($result) && array_is_list($result) ? $result[0] : $result;
    $evidence = json_encode($data);

    expect($data['filterRows'])->toBeGreaterThan(0, $evidence)
        ->and(abs($data['filtersTop'] - $data['labelsBottom']))->toBeLessThan(2, $evidence)
        ->and($data['filtersTop'])->toBeGreaterThanOrEqual(0, $evidence)
        ->and($data['filtersBottom'])->toBeLessThan($data['viewport'] / 2, $evidence);
});
