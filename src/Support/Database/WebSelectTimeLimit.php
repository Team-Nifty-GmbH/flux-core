<?php

namespace FluxErp\Support\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Throwable;

class WebSelectTimeLimit
{
    protected const int ERROR_EXECUTION_TIME_EXCEEDED = 3024;

    protected int $exemptions = 0;

    public static function hasAborted(?Throwable $exception): bool
    {
        while ($exception && ! $exception instanceof PDOException) {
            $exception = $exception->getPrevious();
        }

        return data_get($exception?->errorInfo, 1) === static::ERROR_EXECUTION_TIME_EXCEEDED;
    }

    public function apply(Connection $connection): void
    {
        if (! $this->isResponsibleFor($connection)) {
            return;
        }

        if (($pdo = $connection->getRawPdo()) instanceof Closure) {
            $connection->setPdo(fn (): PDO => $this->setLimit($pdo()));
        }

        if (($readPdo = $connection->getRawReadPdo()) instanceof Closure) {
            $connection->setReadPdo(fn (): PDO => $this->setLimit($readPdo()));
        }

        $this->refresh($connection);
    }

    public function endExemption(): void
    {
        $this->exemptions = max(0, $this->exemptions - 1);

        $this->refreshOpenConnections();
    }

    public function exempt(): void
    {
        $this->exemptions++;

        $this->refreshOpenConnections();
    }

    protected function isResponsibleFor(Connection $connection): bool
    {
        return ! app()->runningInConsole()
            && config('flux.database.web_select_time_limit') > 0
            && $connection->getDriverName() === 'mysql';
    }

    protected function refresh(Connection $connection): void
    {
        foreach ([$connection->getRawPdo(), $connection->getRawReadPdo()] as $pdo) {
            if ($pdo instanceof PDO) {
                $this->setLimit($pdo);
            }
        }
    }

    protected function refreshOpenConnections(): void
    {
        foreach (DB::getConnections() as $connection) {
            if ($this->isResponsibleFor($connection)) {
                $this->refresh($connection);
            }
        }
    }

    protected function setLimit(PDO $pdo): PDO
    {
        if (str_contains($pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB')) {
            return $pdo;
        }

        $limit = $this->exemptions > 0
            ? 'DEFAULT'
            : config('flux.database.web_select_time_limit') * 1000;

        try {
            $pdo->exec('SET SESSION max_execution_time = ' . $limit);
        } catch (PDOException) {
        }

        return $pdo;
    }
}
