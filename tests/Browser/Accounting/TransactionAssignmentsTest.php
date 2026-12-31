<?php

use FluxErp\Models\BankConnection;
use FluxErp\Models\Transaction;

beforeEach(function (): void {
    $this->transaction = Transaction::factory()->create([
        'bank_connection_id' => BankConnection::factory()
            ->create(['name' => 'Main Business Account 0001'])
            ->getKey(),
        'amount' => 1250.5,
        'counterpart_name' => 'Example Trading Company International Ltd',
        'counterpart_iban' => 'DE02120300000000202051',
        'purpose' => 'Invoice 1001',
    ]);
});

test('counterpart keeps a readable width on a phone', function (): void {
    $page = visit(route('accounting.transaction-assignments'))->resize(390, 844);

    $page->assertSee('Example Trading Company International Ltd');

    $lines = $page->script(<<<'JS'
        () => {
            const lineCount = (text) => {
                const element = Array.from(document.querySelectorAll('div'))
                    .find((node) => node.children.length === 0 && node.textContent === text);
                const range = document.createRange();
                range.selectNodeContents(element);

                return new Set(Array.from(range.getClientRects()).map((rect) => Math.round(rect.top))).size;
            };

            return [
                lineCount('Example Trading Company International Ltd'),
                lineCount('DE02120300000000202051'),
                document.documentElement.scrollWidth - window.innerWidth,
            ];
        }
    JS);

    expect($lines[0])->toBeLessThanOrEqual(2)
        ->and($lines[1])->toBe(1)
        ->and($lines[2])->toBeLessThanOrEqual(0);
});

test('secondary actions sit behind more on a phone', function (): void {
    $page = visit(route('accounting.transaction-assignments'))->resize(390, 844);

    $page->assertVisible('button:has-text("Assign order")')
        ->assertMissing('button:has-text("Assign ledger account")')
        ->assertMissing('button:has-text("Assign loan installment")')
        ->assertMissing('button:text-is("Ignore transaction")')
        ->click('button:has-text("More")')
        ->assertVisible('button:has-text("Assign ledger account")')
        ->assertVisible('button:has-text("Assign loan installment")')
        ->click('button:text-is("Ignore transaction")');

    $page->assertVisible('button:text-is("Dont ignore transaction")');

    expect($this->transaction->refresh()->is_ignored)->toBeTrue();
});

test('all actions stay visible on a desktop', function (): void {
    visit(route('accounting.transaction-assignments'))
        ->resize(1280, 900)
        ->assertVisible('button:has-text("Assign order")')
        ->assertVisible('button:has-text("Assign ledger account")')
        ->assertVisible('button:has-text("Assign loan installment")')
        ->assertVisible('button:text-is("Ignore transaction")')
        ->assertMissing('button:has-text("More")');
});
