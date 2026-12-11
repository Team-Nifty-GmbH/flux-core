<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Livewire\DataTables\OrderPositionList;
use FluxErp\Livewire\Widgets\NetAmountByLedgerAccountAndMonth;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use TeamNiftyGmbH\DataTable\Helpers\SessionFilter;

beforeEach(function (): void {
    $this->revenueAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'number' => '8400',
        'name' => 'Revenue 19',
        'ledger_account_type_enum' => 'revenue',
    ]);

    $this->expenseAccount = LedgerAccount::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'number' => '3400',
        'name' => 'Goods 19',
        'ledger_account_type_enum' => 'expense',
    ]);

    $address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
    ]);

    $paymentType = PaymentType::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['is_default' => false]);

    $this->orderDefaults = [
        'tenant_id' => $this->dbTenant->getKey(),
        'language_id' => Language::factory()->create()->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create(['is_default' => true])->getKey(),
        'address_invoice_id' => $address->getKey(),
        'address_delivery_id' => $address->getKey(),
        'is_locked' => false,
    ];

    $this->orderTypes = collect(OrderTypeEnum::cases())
        ->mapWithKeys(fn (OrderTypeEnum $enum) => [
            $enum->value => OrderType::factory()->create([
                'order_type_enum' => $enum,
                'is_active' => true,
            ]),
        ]);

    $this->createInvoice = function (
        OrderTypeEnum $type,
        ?string $invoiceDate,
        array $positions,
        ?string $invoiceNumber = 'INV'
    ): Order {
        $order = Order::factory()->create(array_merge($this->orderDefaults, [
            'order_type_id' => $this->orderTypes[$type->value]->getKey(),
            'invoice_number' => $invoiceNumber ? $invoiceNumber . '-' . uniqid() : null,
            'invoice_date' => $invoiceDate,
        ]));

        foreach ($positions as $position) {
            OrderPosition::factory()->create(array_merge([
                'tenant_id' => $this->dbTenant->getKey(),
                'order_id' => $order->getKey(),
                'is_free_text' => false,
                'is_alternative' => false,
            ], $position));
        }

        return $order;
    };

    // Positions are stored signed: refunds and retoures negative, purchases negative,
    // purchase refunds positive.
    $this->march = ($this->createInvoice)(OrderTypeEnum::Order, '2026-03-15', [
        ['ledger_account_id' => $this->revenueAccount->getKey(), 'total_net_price' => 100],
        ['ledger_account_id' => $this->revenueAccount->getKey(), 'total_net_price' => 50],
        [
            'ledger_account_id' => $this->revenueAccount->getKey(),
            'total_net_price' => 999,
            'is_alternative' => true,
        ],
        ['ledger_account_id' => null, 'total_net_price' => 10],
    ]);
    $this->refund = ($this->createInvoice)(OrderTypeEnum::Refund, '2026-03-20', [
        ['ledger_account_id' => $this->revenueAccount->getKey(), 'total_net_price' => -30],
    ]);
    $this->april = ($this->createInvoice)(OrderTypeEnum::Order, '2026-04-02', [
        ['ledger_account_id' => $this->revenueAccount->getKey(), 'total_net_price' => 200],
    ]);
    $this->notInvoiced = ($this->createInvoice)(OrderTypeEnum::Order, '2026-03-10', [
        ['ledger_account_id' => $this->revenueAccount->getKey(), 'total_net_price' => 5000],
    ], null);
    $this->otherYear = ($this->createInvoice)(OrderTypeEnum::Order, '2025-12-31', [
        ['ledger_account_id' => $this->revenueAccount->getKey(), 'total_net_price' => 7000],
    ]);
    $this->purchase = ($this->createInvoice)(OrderTypeEnum::Purchase, '2026-03-05', [
        ['ledger_account_id' => $this->expenseAccount->getKey(), 'total_net_price' => -400],
    ]);
    $this->purchaseRefund = ($this->createInvoice)(OrderTypeEnum::PurchaseRefund, '2026-03-25', [
        ['ledger_account_id' => $this->expenseAccount->getKey(), 'total_net_price' => 40],
    ]);
});

function netAmountWidget(string $direction = 'sales')
{
    return Livewire::test(NetAmountByLedgerAccountAndMonth::class)
        ->set('timeFrame', TimeFrameEnum::Custom)
        ->set('start', '2026-01-01')
        ->set('end', '2026-12-31')
        ->set('direction', $direction)
        ->call('calculateByTimeFrame');
}

test('renders successfully', function (): void {
    Livewire::test(NetAmountByLedgerAccountAndMonth::class)
        ->assertOk();
});

test('sums sales net amounts per ledger account and invoice month', function (): void {
    netAmountWidget()
        ->assertSet('months', ['2026-03', '2026-04'])
        ->assertSet('rows', [
            [
                'id' => null,
                'label' => __('Not Assigned'),
                'months' => ['2026-03' => '10.00'],
                'total' => '10.00',
            ],
            [
                'id' => $this->revenueAccount->getKey(),
                'label' => '8400 Revenue 19',
                'months' => ['2026-03' => '120.00', '2026-04' => '200.00'],
                'total' => '320.00',
            ],
        ])
        ->assertSet('totals', ['2026-03' => '130.00', '2026-04' => '200.00']);
});

test('shows purchase separately with expenses positive and refunds negative', function (): void {
    netAmountWidget('purchase')
        ->assertSet('months', ['2026-03'])
        ->assertSet('rows', [
            [
                'id' => $this->expenseAccount->getKey(),
                'label' => '3400 Goods 19',
                'months' => ['2026-03' => '360.00'],
                'total' => '360.00',
            ],
        ])
        ->assertSet('totals', ['2026-03' => '360.00'])
        ->assertSet('total', '360.00');
});

test('soft deleted orders are not counted', function (): void {
    $this->march->delete();

    netAmountWidget()
        ->assertSet('totals', ['2026-03' => '-30.00', '2026-04' => '200.00'])
        ->assertSet('total', '170.00');
});

test('unknown direction falls back to sales', function (): void {
    netAmountWidget('foo')
        ->assertSet('direction', 'sales')
        ->assertSet('months', ['2026-03', '2026-04']);
});

test('show filters order positions of the clicked cell', function (): void {
    netAmountWidget()
        ->call('show', $this->revenueAccount->getKey(), '2026-03')
        ->assertRedirect(route('orders.order-positions'));

    $sessionFilter = SessionFilter::retrieve(
        Livewire::new(OrderPositionList::class)->getCacheKey()
    );
    $query = OrderPosition::query();
    $sessionFilter->getClosure()($query);

    expect(
        $query->pluck('order_id')
            ->unique()
            ->sort()
            ->values()
            ->all()
    )
        ->toBe(
            collect([$this->march->getKey(), $this->refund->getKey()])
                ->sort()
                ->values()
                ->all()
        )
        ->and($query->sum('total_net_price'))
        ->toEqual(120);
});

test('show filters purchase positions of the clicked cell', function (): void {
    netAmountWidget('purchase')->call('show', $this->expenseAccount->getKey(), '2026-03');

    expect(
        filteredPositions()
            ->pluck('order_id')
            ->sort()
            ->values()
            ->all()
    )
        ->toBe(
            collect([$this->purchase->getKey(), $this->purchaseRefund->getKey()])
                ->sort()
                ->values()
                ->all()
        );
});

test('show keeps the drill down inside the time frame', function (): void {
    ($this->createInvoice)(OrderTypeEnum::Order, '2026-03-05', [
        ['ledger_account_id' => $this->revenueAccount->getKey(), 'total_net_price' => 80],
    ]);

    Livewire::test(NetAmountByLedgerAccountAndMonth::class)
        ->set('timeFrame', TimeFrameEnum::Custom)
        ->set('start', '2026-03-10')
        ->set('end', '2026-03-17')
        ->call('calculateByTimeFrame')
        ->assertSet('totals', ['2026-03' => '160.00'])
        ->call('show', $this->revenueAccount->getKey(), '2026-03');

    expect(
        filteredPositions()
            ->pluck('order_id')
            ->unique()
            ->values()
            ->all()
    )
        ->toBe([$this->march->getKey()]);
});

test('show opens the clicked month on a day the month does not have', function (): void {
    $february = ($this->createInvoice)(OrderTypeEnum::Order, '2026-02-10', [
        ['ledger_account_id' => $this->revenueAccount->getKey(), 'total_net_price' => 70],
    ]);
    $this->travelTo('2026-03-31 12:00:00');

    netAmountWidget()->call('show', $this->revenueAccount->getKey(), '2026-02');

    expect(
        filteredPositions()
            ->pluck('order_id')
            ->unique()
            ->values()
            ->all()
    )
        ->toBe([$february->getKey()]);
});

test('show ignores a month that is not in the table', function (): void {
    netAmountWidget()
        ->call('show', $this->revenueAccount->getKey(), '2026-13')
        ->assertNoRedirect();

    expect(
        SessionFilter::retrieve(Livewire::new(OrderPositionList::class)->getCacheKey())
    )
        ->toBeNull();
});

test('show filters positions without ledger account', function (): void {
    netAmountWidget()->call('show', null, '2026-03');

    $sessionFilter = SessionFilter::retrieve(
        Livewire::new(OrderPositionList::class)->getCacheKey()
    );
    $query = OrderPosition::query();
    $sessionFilter->getClosure()($query);

    expect(
        $query->pluck('total_net_price')
            ->map(fn ($value) => (float) $value)
            ->all()
    )
        ->toBe([10.0]);
});

test('export downloads the aggregated rows as xlsx', function (): void {
    $this->travelTo('2026-11-30 12:00:00');

    $component = netAmountWidget()
        ->call('export')
        ->assertFileDownloaded('net-amount-by-ledger-account-and-month_2026-11-30T12:00.xlsx');

    $file = tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($file, base64_decode(data_get($component->effects, 'download.content')));
    $sheet = IOFactory::load($file)->getActiveSheet()->toArray();
    unlink($file);

    expect(array_slice($sheet, 1))->toEqual([
        [null, null, '2026-03', 10],
        ['8400', 'Revenue 19', '2026-03', 120],
        ['8400', 'Revenue 19', '2026-04', 200],
    ]);
});

test('switching direction recalculates', function (): void {
    netAmountWidget()
        ->set('direction', 'purchase')
        ->assertSet('months', ['2026-03'])
        ->assertSet('totals', ['2026-03' => '360.00']);
});

function filteredPositions(): Illuminate\Support\Collection
{
    $query = OrderPosition::query();
    SessionFilter::retrieve(Livewire::new(OrderPositionList::class)->getCacheKey())
        ->getClosure()($query);

    return $query->get();
}
