<?php

use FluxErp\Actions\ContactBankConnection\CalculateContactBankConnectionBalance;
use FluxErp\Actions\Transaction\CreateTransaction;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->creditAccount = ContactBankConnection::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'is_credit_account' => true,
    ]);

    $this->queries = [];
    DB::listen(function (QueryExecuted $query): void {
        $this->queries[] = Str::lower($query->sql);
    });
});

function lockingQueries(array $queries, string $table): array
{
    return array_values(array_filter(
        $queries,
        fn (string $sql): bool => Str::contains($sql, 'from `' . $table . '`')
            && Str::contains($sql, ['for update', 'for share', 'lock in share mode'])
    ));
}

test('calculate balance sums the transactions of the credit account', function (): void {
    foreach ([50, 25, -10] as $amount) {
        CreateTransaction::make([
            'contact_bank_connection_id' => $this->creditAccount->getKey(),
            'value_date' => '2026-04-01',
            'booking_date' => '2026-04-01',
            'amount' => $amount,
        ])->validate()->execute();
    }

    $result = CalculateContactBankConnectionBalance::make(['id' => $this->creditAccount->getKey()])
        ->validate()
        ->execute();

    expect(bccomp($result->balance, 65))->toBe(0);
});

test('calculate balance locks the credit account and reads the sum with a lock', function (): void {
    CalculateContactBankConnectionBalance::make(['id' => $this->creditAccount->getKey()])
        ->validate()
        ->execute();

    expect(lockingQueries($this->queries, 'contact_bank_connections'))->toHaveCount(1)
        ->and(lockingQueries($this->queries, 'transactions'))->toHaveCount(1);
});

test('create transaction locks the credit account before it writes the booking', function (): void {
    CreateTransaction::make([
        'contact_bank_connection_id' => $this->creditAccount->getKey(),
        'value_date' => '2026-04-01',
        'booking_date' => '2026-04-01',
        'amount' => 50,
    ])->validate()->execute();

    $lock = array_search(lockingQueries($this->queries, 'contact_bank_connections')[0] ?? null, $this->queries);
    $insert = array_search(
        Arr::first($this->queries, fn (string $sql): bool => Str::startsWith($sql, 'insert into `transactions`')),
        $this->queries
    );

    expect($lock)->not->toBeFalse()
        ->and($insert)->not->toBeFalse()
        ->and($lock)->toBeLessThan($insert);
});
