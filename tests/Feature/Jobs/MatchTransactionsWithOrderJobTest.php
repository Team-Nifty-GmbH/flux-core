<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Jobs\Accounting\MatchTransactionsWithOrderJob;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Pivots\OrderTransaction;
use FluxErp\Models\PriceList;
use FluxErp\Models\SerialNumberRange;
use FluxErp\Models\Transaction;
use FluxErp\Settings\AccountingSettings;

beforeEach(function (): void {
    AccountingSettings::fake([
        'auto_accept_secure_transaction_matches' => true,
        'auto_send_reminders' => false,
    ]);

    $this->contact = Contact::factory()
        ->create();

    $this->address = Address::factory()
        ->state([
            'contact_id' => $this->contact->getKey(),
        ])
        ->for($this->contact, 'contact')
        ->create();

    $this->contact->update([
        'main_address_id' => $this->address->getKey(),
    ]);

    $this->orderType = OrderType::factory()
        ->state([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])
        ->create();

    $this->iban = fake()->iban();

    ContactBankConnection::factory()
        ->state([
            'contact_id' => $this->contact->getKey(),
            'iban' => $this->iban,
        ])
        ->create();

    SerialNumberRange::factory()
        ->state([
            'tenant_id' => $this->dbTenant->getKey(),
            'model_type' => morph_alias(Order::class),
            'model_id' => null,
            'type' => 'invoice_number',
            'current_number' => 1700,
            'prefix' => 'TNRRe-',
            'suffix' => null,
            'length' => 4,
        ])
        ->create();
});

test('does not match already paid orders by partial invoice number and total gross price', function (): void {
    Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory(), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'address_invoice_id' => $this->address->getKey(),
            'contact_id' => $this->contact->getKey(),
            'tenant_id' => $this->dbTenant->getKey(),
            'total_gross_price' => 60.69,
            'balance' => 0,
            'invoice_date' => now()->subMonth(),
            'invoice_number' => 'TNRRe-0042',
            'is_locked' => true,
        ])
        ->create();

    $openOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory(), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'address_invoice_id' => $this->address->getKey(),
            'contact_id' => $this->contact->getKey(),
            'tenant_id' => $this->dbTenant->getKey(),
            'total_gross_price' => 60.69,
            'balance' => 60.69,
            'invoice_date' => now()->subDay(),
            'invoice_number' => 'TNRRe-1608',
            'is_locked' => true,
        ])
        ->create();

    $openOrder->update(['balance' => 60.69]);

    $transaction = Transaction::factory()
        ->state([
            'value_date' => now(),
            'booking_date' => now(),
            'amount' => 60.69,
            'balance' => 60.69,
            'purpose' => 'TNRRe-1608 vom 28.02.2026 EREF: TNRRe-1608',
            'counterpart_name' => $this->contact->main_address?->name ?? 'Test',
            'counterpart_iban' => $this->iban,
            'is_ignored' => false,
        ])
        ->create();

    $job = new MatchTransactionsWithOrderJob([$transaction->getKey()]);
    $job->handle();

    $assignments = OrderTransaction::query()
        ->where('transaction_id', $transaction->getKey())
        ->get();

    // Should only match the open order, not the paid one
    expect($assignments)->toHaveCount(1);
    expect($assignments->first()->order_id)->toBe($openOrder->getKey());
    expect((float) $assignments->first()->amount)->toBe(60.69);
    expect($assignments->first()->is_accepted)->toBeTrue();
});

test('extracts invoice numbers using serial number range pattern instead of blind word splitting', function (): void {
    // Create multiple paid orders with same amount and matching prefix
    foreach (['TNRRe-0042', 'TNRRe-0692', 'TNRRe-1227'] as $invoiceNumber) {
        Order::factory()
            ->for(Currency::factory(), 'currency')
            ->for(Language::factory(), 'language')
            ->for(PriceList::factory(), 'priceList')
            ->for(PaymentType::factory(), 'paymentType')
            ->for($this->orderType, 'orderType')
            ->state([
                'address_invoice_id' => $this->address->getKey(),
                'contact_id' => $this->contact->getKey(),
                'tenant_id' => $this->dbTenant->getKey(),
                'total_gross_price' => 60.69,
                'balance' => 0,
                'invoice_date' => now()->subMonths(3),
                'invoice_number' => $invoiceNumber,
                'is_locked' => true,
            ])
            ->create();
    }

    // Create the open order that should be the only match
    $openOrder = Order::factory()
        ->for(Currency::factory(), 'currency')
        ->for(Language::factory(), 'language')
        ->for(PriceList::factory(), 'priceList')
        ->for(PaymentType::factory(), 'paymentType')
        ->for($this->orderType, 'orderType')
        ->state([
            'address_invoice_id' => $this->address->getKey(),
            'contact_id' => $this->contact->getKey(),
            'tenant_id' => $this->dbTenant->getKey(),
            'total_gross_price' => 60.69,
            'balance' => 60.69,
            'invoice_date' => now()->subDay(),
            'invoice_number' => 'TNRRe-1608',
            'is_locked' => true,
        ])
        ->create();

    $openOrder->update(['balance' => 60.69]);

    $transaction = Transaction::factory()
        ->state([
            'value_date' => now(),
            'booking_date' => now(),
            'amount' => 60.69,
            'balance' => 60.69,
            'purpose' => 'TNRRe-1608 vom 28.02.2026 TAN1:SecureGo plus EREF: TNRRe-1608 MREF: 34',
            'counterpart_name' => $this->contact->main_address?->name ?? 'Test',
            'counterpart_iban' => $this->iban,
            'is_ignored' => false,
        ])
        ->create();

    $job = new MatchTransactionsWithOrderJob([$transaction->getKey()]);
    $job->handle();

    $assignments = OrderTransaction::query()
        ->where('transaction_id', $transaction->getKey())
        ->get();

    // Word "TNRRe" from splitting by "-" must NOT match all orders with that prefix
    // Only the exact invoice number TNRRe-1608 should be matched
    expect($assignments)->toHaveCount(1);
    expect($assignments->first()->order_id)->toBe($openOrder->getKey());
});

describe('pending assignments', function (): void {
    beforeEach(function (): void {
        AccountingSettings::fake([
            'auto_accept_secure_transaction_matches' => false,
            'auto_send_reminders' => false,
        ]);

        $this->createInvoice = function (string $invoiceNumber, float $total, int $daysAgo = 10): Order {
            $order = Order::factory()
                ->for(Currency::factory(), 'currency')
                ->for(Language::factory(), 'language')
                ->for(PriceList::factory(), 'priceList')
                ->for(PaymentType::factory(), 'paymentType')
                ->for($this->orderType, 'orderType')
                ->create([
                    'address_invoice_id' => $this->address->getKey(),
                    'contact_id' => $this->contact->getKey(),
                    'tenant_id' => $this->dbTenant->getKey(),
                    'total_gross_price' => $total,
                    'invoice_date' => now()->subDays($daysAgo),
                    'invoice_number' => $invoiceNumber,
                    'is_locked' => true,
                ]);

            $order->update(['balance' => $total]);

            return $order;
        };

        $this->createPayment = fn (float $amount, string $purpose = 'Payment'): Transaction => Transaction::factory()
            ->create([
                'value_date' => now(),
                'booking_date' => now(),
                'amount' => $amount,
                'balance' => $amount,
                'purpose' => $purpose,
                'counterpart_name' => 'Unrelated Name',
                'counterpart_iban' => $this->iban,
                'is_ignored' => false,
            ]);

        // [transaction_id, order_id, amount] of every assignment, one job run per payment in the given order
        $this->matchInOrder = function (Transaction ...$payments): array {
            foreach ($payments as $payment) {
                (new MatchTransactionsWithOrderJob([$payment->getKey()]))->handle();
            }

            return OrderTransaction::query()
                ->orderBy('pivot_id')
                ->get()
                ->map(fn (OrderTransaction $assignment): array => [
                    $assignment->transaction_id,
                    $assignment->order_id,
                    (float) $assignment->amount,
                ])
                ->all();
        };
    });

    test('suggests an invoice for only one of two equal payments', function (string $purpose): void {
        $invoice = ($this->createInvoice)('TNRRe-2001', 100);
        $first = ($this->createPayment)(100, $purpose);
        $second = ($this->createPayment)(100, $purpose);

        expect(($this->matchInOrder)($first, $second))
            ->toBe([[$first->getKey(), $invoice->getKey(), 100.0]]);
    })->with([
        'amount only' => 'Payment',
        'invoice number in purpose' => 'TNRRe-2001',
    ]);

    test('suggests an invoice for only one of two equal payments within a single run', function (): void {
        ($this->createInvoice)('TNRRe-2001', 100);
        ($this->createPayment)(100);
        ($this->createPayment)(100);

        (new MatchTransactionsWithOrderJob())->handle();

        expect(OrderTransaction::query()->count())->toBe(1);
    });

    test('spreads equal payments over equal invoices', function (): void {
        $older = ($this->createInvoice)('TNRRe-2001', 100, 40);
        $newer = ($this->createInvoice)('TNRRe-2002', 100, 10);
        $first = ($this->createPayment)(100);
        $second = ($this->createPayment)(100);

        expect(($this->matchInOrder)($first, $second))->toBe([
            [$first->getKey(), $newer->getKey(), 100.0],
            [$second->getKey(), $older->getKey(), 100.0],
        ]);
    });

    test('suggests partial payments up to the invoice total', function (): void {
        $invoice = ($this->createInvoice)('TNRRe-2001', 100);
        $first = ($this->createPayment)(40, 'TNRRe-2001');
        $second = ($this->createPayment)(70, 'TNRRe-2001');
        $third = ($this->createPayment)(10, 'TNRRe-2001');

        expect(($this->matchInOrder)($first, $second, $third))->toBe([
            [$first->getKey(), $invoice->getKey(), 40.0],
            [$second->getKey(), $invoice->getKey(), 60.0],
        ]);
    });

    test('suggests a payment reduced by a cash discount', function (): void {
        $invoice = ($this->createInvoice)('TNRRe-2001', 100);
        $payment = ($this->createPayment)(98, 'TNRRe-2001 less 2% discount');

        expect(($this->matchInOrder)($payment))
            ->toBe([[$payment->getKey(), $invoice->getKey(), 98.0]]);
    });

    test('suggests every invoice of a collective payment', function (): void {
        $first = ($this->createInvoice)('TNRRe-2001', 100);
        $second = ($this->createInvoice)('TNRRe-2002', 200);
        $payment = ($this->createPayment)(300, 'TNRRe-2001 TNRRe-2002');

        expect(($this->matchInOrder)($payment))->toEqualCanonicalizing([
            [$payment->getKey(), $first->getKey(), 100.0],
            [$payment->getKey(), $second->getKey(), 200.0],
        ]);
    });

    test('suggests a credit note for only one of two equal refunds', function (): void {
        $creditNote = ($this->createInvoice)('TNRRe-2001', -100);
        $first = ($this->createPayment)(-100);
        $second = ($this->createPayment)(-100);

        expect(($this->matchInOrder)($first, $second))
            ->toBe([[$first->getKey(), $creditNote->getKey(), -100.0]]);
    });

    test('suggests an invoice again once the pending payment is deleted', function (): void {
        $invoice = ($this->createInvoice)('TNRRe-2001', 100);
        $first = ($this->createPayment)(100);
        $second = ($this->createPayment)(100);
        ($this->matchInOrder)($first);
        $first->delete();

        expect(($this->matchInOrder)($second))
            ->toContain([$second->getKey(), $invoice->getKey(), 100.0]);
    });

    test('prefers the open invoice named in the purpose over one with the same amount', function (): void {
        $named = ($this->createInvoice)('TNRRe-2001', 250);
        ($this->createInvoice)('TNRRe-2002', 100);
        $payment = ($this->createPayment)(100, 'Installment TNRRe-2001');

        expect(($this->matchInOrder)($payment))
            ->toBe([[$payment->getKey(), $named->getKey(), 100.0]]);
    });

    test('does not move a second payment for a named invoice to another one with the same amount', function (): void {
        $named = ($this->createInvoice)('TNRRe-2001', 100);
        ($this->createInvoice)('TNRRe-2002', 100);
        $first = ($this->createPayment)(100, 'TNRRe-2001');
        $second = ($this->createPayment)(100, 'TNRRe-2001');

        expect(($this->matchInOrder)($first, $second))
            ->toBe([[$first->getKey(), $named->getKey(), 100.0]]);
    });

    test('still matches by amount when the purpose names a paid invoice', function (): void {
        ($this->createInvoice)('TNRRe-2001', 100, 40)->update(['balance' => 0]);
        $open = ($this->createInvoice)('TNRRe-2002', 100);
        $payment = ($this->createPayment)(100, 'Standing order TNRRe-2001');

        expect(($this->matchInOrder)($payment))
            ->toBe([[$payment->getKey(), $open->getKey(), 100.0]]);
    });
});
