<?php

namespace FluxErp\Console\Commands;

use ErrorException;
use FluxErp\Jobs\SyncMailAccountJob;
use FluxErp\Models\MailAccount;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\ImapBadRequestException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\Exceptions\RuntimeException;

class MailListenCommand extends Command
{
    protected $description = 'Listen for new mails via IMAP IDLE and sync the inbox, and the junk folder where the server supports NOTIFY, as soon as one arrives.';

    protected $signature = 'flux:mail-listen {--account= : Listen on this mail account only}';

    public function handle(): int
    {
        $restartSignal = Cache::get('illuminate:queue:restart');

        return $this->option('account')
            ? $this->listen((int) $this->option('account'), $restartSignal)
            : $this->supervise($restartSignal);
    }

    protected function dispatchJob(SyncMailAccountJob $job): bool
    {
        if (! (new UniqueLock(app(Repository::class)))->acquire($job)) {
            return false;
        }

        app(Dispatcher::class)->dispatch($job);

        return true;
    }

    protected function listen(int $accountId, mixed $restartSignal): int
    {
        $mailAccount = $this->listenableAccounts()
            ->whereKey($accountId)
            ->first();
        $inbox = $mailAccount?->mailFolders()
            ->where('slug', 'INBOX')
            ->where('is_active', true)
            ->first();

        if (is_null($inbox)) {
            return static::FAILURE;
        }

        $junk = $mailAccount->mailFolders()
            ->whereKeyNot($inbox->getKey())
            ->where('is_junk', true)
            ->where('is_active', true)
            ->first();
        $failingSince = null;
        $pendingFolderIds = [];

        while (! $this->shouldRestart($restartSignal)) {
            try {
                $client = $mailAccount->getImapClient();

                if (is_null($client)) {
                    return static::FAILURE;
                }

                $connection = $client->getConnection();

                $capabilities = $connection->getCapabilities()->validatedData();

                if (! in_array('IDLE', $capabilities)) {
                    return static::INVALID;
                }

                // ponytail: without NOTIFY the junk folder stays with the regular sync, a second IDLE
                // connection per account would double the server's inotify instances
                $watchesJunk = $junk && in_array('NOTIFY', $capabilities);

                if ($watchesJunk) {
                    try {
                        $connection->requestAndResponse(
                            'NOTIFY SET (selected (MessageNew MessageExpunge)) (mailboxes '
                            . $connection->escapeString($junk->slug) . ' (MessageNew MessageExpunge))'
                        );
                    } catch (ImapBadRequestException|ImapServerErrorException) {
                        $watchesJunk = false;
                    }
                }

                $client->openFolder($inbox->slug, true);
                $failingSince = null;

                while (! $this->shouldRestart($restartSignal)) {
                    $connection->idle();
                    $renewAt = now()->addMinutes(5);

                    while (now()->lessThan($renewAt) && ! $this->shouldRestart($restartSignal)) {
                        try {
                            $line = $connection->nextLine(Response::empty());
                        } catch (RuntimeException $exception) {
                            if (! str_contains($exception->getMessage(), 'empty response')
                                || data_get($connection->meta(), 'eof')
                            ) {
                                throw $exception;
                            }

                            $line = '';
                        }

                        if (stripos($line, 'EXISTS') !== false) {
                            $pendingFolderIds[$inbox->getKey()] = true;
                        }

                        if ($watchesJunk && stripos($line, '* STATUS') === 0) {
                            $pendingFolderIds[$junk->getKey()] = true;
                        }

                        foreach (array_keys($pendingFolderIds) as $mailFolderId) {
                            if ($this->dispatchJob(
                                app(SyncMailAccountJob::class, [
                                    'email' => $mailAccount,
                                    'onlyFolders' => false,
                                    'mailFolderId' => $mailFolderId,
                                ])
                            )) {
                                unset($pendingFolderIds[$mailFolderId]);
                            }
                        }
                    }

                    $connection->done();
                }
            } catch (ConnectionFailedException|RuntimeException|ErrorException $exception) {
                $failingSince ??= now();
                $pendingFolderIds[$inbox->getKey()] = true;

                if ($junk) {
                    $pendingFolderIds[$junk->getKey()] = true;
                }

                if ($failingSince->diffInMinutes(now()) >= 30) {
                    report($exception);
                    $failingSince = now();
                }

                Sleep::for(30)->seconds();
            } finally {
                $mailAccount->disconnectImapClient();
            }
        }

        return static::SUCCESS;
    }

    protected function listenableAccounts(): Builder
    {
        return resolve_static(MailAccount::class, 'query')
            ->whereNotNull('host')
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('protocol')
                ->orWhere('protocol', 'imap')
            )
            ->where('failed_logins', '<', MailAccount::MAX_FAILED_LOGINS)
            ->whereHas('mailFolders', fn (Builder $query): Builder => $query
                ->where('slug', 'INBOX')
                ->where('is_active', true)
            );
    }

    protected function shouldRestart(mixed $restartSignal): bool
    {
        return Cache::get('illuminate:queue:restart') !== $restartSignal;
    }

    protected function supervise(mixed $restartSignal): int
    {
        /** @var array<int, InvokedProcess> $processes */
        $processes = [];
        $versions = [];
        $withoutIdle = [];

        while (! $this->shouldRestart($restartSignal)) {
            $accounts = $this->listenableAccounts()
                ->pluck('updated_at', 'id')
                ->map(fn (mixed $updatedAt): string => (string) $updatedAt);

            foreach ($processes as $accountId => $process) {
                if ($accounts->get($accountId) !== $versions[$accountId]) {
                    $process->stop();
                    unset($processes[$accountId], $versions[$accountId]);
                } elseif (! $process->running() && $process->wait()->exitCode() === static::INVALID) {
                    $withoutIdle[$accountId] = $versions[$accountId];
                    unset($processes[$accountId], $versions[$accountId]);
                }
            }

            foreach ($accounts as $accountId => $version) {
                if (($withoutIdle[$accountId] ?? null) === $version
                    || ($processes[$accountId] ?? null)?->running()
                ) {
                    continue;
                }

                $processes[$accountId] = Process::path(base_path())
                    ->forever()
                    ->start([PHP_BINARY, 'artisan', $this->getName(), '--account=' . $accountId]);
                $versions[$accountId] = $version;
            }

            Sleep::for(60)->seconds();
        }

        foreach ($processes as $process) {
            $process->stop();
        }

        return static::SUCCESS;
    }
}
