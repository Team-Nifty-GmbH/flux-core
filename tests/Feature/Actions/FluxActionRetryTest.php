<?php

use FluxErp\Tests\Fixtures\Actions\PullsDataFixture;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    PullsDataFixture::$attempts = 0;
    PullsDataFixture::$failOnAttempt = 1;

    // Tests run inside a transaction, so the action would never open its own.
    // Run the callback again after a deadlock, the way DB::transaction() does.
    DB::partialMock()
        ->shouldReceive('transactionLevel')
        ->andReturn(0)
        ->shouldReceive('transaction')
        ->andReturnUsing(function (Closure $callback, int $attempts = 1): mixed {
            for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                try {
                    return $callback();
                } catch (DeadlockException $e) {
                    if ($attempt === $attempts) {
                        throw $e;
                    }
                }
            }

            return null;
        });
});

test('a retried action runs on the original data again', function (): void {
    $result = PullsDataFixture::make(['items' => [1, 2, 3]])->execute();

    expect($result)->toBe([1, 2, 3])
        ->and(PullsDataFixture::$attempts)->toBe(2);
});

test('a retried bulk action runs on the original data again', function (): void {
    PullsDataFixture::$failOnAttempt = 2;

    $result = PullsDataFixture::make([
        ['items' => [1]],
        ['items' => [2]],
    ])->execute();

    expect($result)->toBe([[1], [2]])
        ->and(PullsDataFixture::$attempts)->toBe(4);
});
