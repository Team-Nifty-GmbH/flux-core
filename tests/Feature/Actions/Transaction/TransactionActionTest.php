<?php

use FluxErp\Actions\Transaction\CreateTransaction;
use FluxErp\Actions\Transaction\DeleteTransaction;
use FluxErp\Actions\Transaction\UpdateTransaction;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Transaction;

beforeEach(function (): void {
    $this->bankConnection = BankConnection::factory()->create();
});

test('create transaction', function (): void {
    $tx = CreateTransaction::make([
        'bank_connection_id' => $this->bankConnection->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 500.00,
    ])->validate()->execute();

    expect($tx)->toBeInstanceOf(Transaction::class);
});

test('create transaction requires bank_connection or contact_bank_connection', function (): void {
    CreateTransaction::assertValidationErrors([
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 100,
    ], 'bank_connection_id');
});

test('update transaction', function (): void {
    $tx = Transaction::factory()->create([
        'bank_connection_id' => $this->bankConnection->getKey(),
    ]);

    $updated = UpdateTransaction::make([
        'id' => $tx->getKey(),
        'purpose' => 'Invoice payment',
    ])->validate()->execute();

    expect($updated->purpose)->toBe('Invoice payment');
});

test('create transaction stores the end to end reference', function (): void {
    $tx = CreateTransaction::make([
        'bank_connection_id' => $this->bankConnection->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => -800.00,
        'end_to_end_reference' => 'PR-42-7',
    ])->validate()->execute();

    expect($tx->fresh()->end_to_end_reference)->toBe('PR-42-7');
});

test('update transaction stores the end to end reference', function (): void {
    $tx = Transaction::factory()->create([
        'bank_connection_id' => $this->bankConnection->getKey(),
    ]);

    UpdateTransaction::make([
        'id' => $tx->getKey(),
        'end_to_end_reference' => 'PR-42-8',
    ])->validate()->execute();

    expect($tx->fresh()->end_to_end_reference)->toBe('PR-42-8');
});

test('create transaction rejects an end to end reference longer than 255 characters', function (): void {
    CreateTransaction::assertValidationErrors([
        'bank_connection_id' => $this->bankConnection->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 100,
        'end_to_end_reference' => str_repeat('a', 256),
    ], 'end_to_end_reference');
});

test('delete transaction', function (): void {
    $tx = Transaction::factory()->create([
        'bank_connection_id' => $this->bankConnection->getKey(),
    ]);

    expect(DeleteTransaction::make(['id' => $tx->getKey()])
        ->validate()->execute())->toBeTrue();
});

describe('cash book', function (): void {
    beforeEach(function (): void {
        $this->cashBook = BankConnection::factory()->create(['is_cash_book' => true]);
        $this->booking = CreateTransaction::make([
            'bank_connection_id' => $this->cashBook->getKey(),
            'value_date' => '2026-04-01',
            'booking_date' => '2026-04-01',
            'amount' => 50,
            'purpose' => 'Deposit',
        ])->validate()->execute();
    });

    test('a booking cannot be changed', function (string $field, mixed $value): void {
        UpdateTransaction::assertValidationErrors(['id' => $this->booking->getKey(), $field => $value], $field);

        expect($this->booking->refresh())
            ->purpose->toBe('Deposit')
            ->is_ignored->toBeFalse()
            ->and(bccomp($this->booking->amount, 50))->toBe(0);
    })->with([
        'amount' => ['amount', 40],
        'booking date' => ['booking_date', '2026-04-02'],
        'value date' => ['value_date', '2026-04-02'],
        'purpose' => ['purpose', 'Something else'],
        'ignored' => ['is_ignored', true],
    ]);

    test('a booking saved with its own values takes the other fields', function (): void {
        UpdateTransaction::make([
            'id' => $this->booking->getKey(),
            'amount' => 50.0,
            'booking_date' => '2026-04-01',
            'value_date' => '2026-04-01',
            'purpose' => 'Deposit',
            'is_ignored' => false,
            'counterpart_name' => 'Jane Doe',
        ])->validate()->execute();

        expect($this->booking->refresh()->counterpart_name)->toBe('Jane Doe');
    });

    test('a booking cannot be deleted, a counter booking corrects it', function (): void {
        DeleteTransaction::assertValidationErrors(['id' => $this->booking->getKey()], 'id');

        CreateTransaction::make([
            'bank_connection_id' => $this->cashBook->getKey(),
            'value_date' => '2026-04-02',
            'booking_date' => '2026-04-02',
            'amount' => -50,
        ])->validate()->execute();

        expect($this->cashBook->transactions()->count())->toBe(2)
            ->and(bccomp($this->cashBook->transactions()->sum('amount'), 0))->toBe(0);
    });
});
