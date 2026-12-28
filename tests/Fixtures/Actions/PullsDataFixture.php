<?php

namespace FluxErp\Tests\Fixtures\Actions;

use FluxErp\Actions\FluxAction;
use FluxErp\Contracts\SupportsBulkExecution;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Arr;

class PullsDataFixture extends FluxAction implements SupportsBulkExecution
{
    public static int $attempts = 0;

    public static int $failOnAttempt = 1;

    public static function models(): array
    {
        return [];
    }

    public function performAction(): mixed
    {
        $items = Arr::pull($this->data, 'items');

        if (++static::$attempts === static::$failOnAttempt) {
            throw new DeadlockException('Deadlock found when trying to get lock');
        }

        return $items;
    }
}
