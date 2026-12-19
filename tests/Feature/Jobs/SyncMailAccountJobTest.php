<?php

use FluxErp\Contracts\MailSyncDriver;
use FluxErp\Contracts\ReportsSyncProgress;
use FluxErp\Contracts\ShouldBeMonitored;
use FluxErp\Jobs\SyncMailAccountJob;
use FluxErp\Mail\ImapMailSyncDriver;
use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use FluxErp\Traits\IsMonitored;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;

test('sync mail account job is monitored', function (): void {
    expect(is_a(SyncMailAccountJob::class, ShouldBeMonitored::class, true))->toBeTrue()
        ->and(class_uses_recursive(SyncMailAccountJob::class))->toHaveKey(IsMonitored::class);
});

test('sync mail account job name contains the account email', function (): void {
    $mailAccount = MailAccount::factory()->create([
        'email' => 'inbox@example.com',
    ]);

    $job = new SyncMailAccountJob($mailAccount);

    expect($job->getName())->toContain('inbox@example.com');
});

test('imap mail sync driver reports sync progress', function (): void {
    expect(is_a(ImapMailSyncDriver::class, ReportsSyncProgress::class, true))->toBeTrue();
});

test('sync mail account job keeps its unique lock scoped per account and bounded', function (): void {
    expect(is_a(SyncMailAccountJob::class, ShouldBeUnique::class, true))->toBeTrue();

    $first = MailAccount::factory()->create();
    $second = MailAccount::factory()->create();

    expect((new SyncMailAccountJob($first))->uniqueId())
        ->not->toBe((new SyncMailAccountJob($second))->uniqueId())
        ->and((new SyncMailAccountJob($first))->uniqueFor())->toBeGreaterThan(0);
});

test('sync mail account job releases its unique lock after the timeout so a killed run cannot block the account forever', function (): void {
    $account = MailAccount::factory()->create();
    $job = new SyncMailAccountJob($account);
    $lock = new UniqueLock(Cache::store());

    expect($lock->acquire($job))->toBeTrue()
        ->and($lock->acquire($job))->toBeFalse();

    $this->travel($job->uniqueFor() + 1)->seconds();

    expect($lock->acquire($job))->toBeTrue();
});

test('sync mail account job passes a progress callback to the driver', function (): void {
    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->state(['is_active' => true]))
        ->create();

    $spy = new class() implements MailSyncDriver, ReportsSyncProgress
    {
        public array $callbacks = [];

        public array $syncedFolders = [];

        public function syncFolders(MailAccount $account): array
        {
            return [];
        }

        public function syncMessages(MailFolder $folder): void
        {
            $this->syncedFolders[] = $folder->getKey();
        }

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }

        public function withProgressCallback(?Closure $callback): static
        {
            $this->callbacks[] = $callback;

            return $this;
        }
    };

    app(MailDriverManager::class)->extend('imap', fn () => $spy);

    (new SyncMailAccountJob($mailAccount))->handle();

    expect($spy->syncedFolders)->toBe([$mailAccount->mailFolders->first()->getKey()])
        ->and(array_filter($spy->callbacks))->toHaveCount(1)
        ->and(end($spy->callbacks))->toBeNull();
});

test('sync mail account job limited to one folder syncs only that folder without listing the folders', function (): void {
    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->count(3)->state(['is_active' => true]))
        ->create();
    $folder = $mailAccount->mailFolders->get(1);

    $spy = new class() implements MailSyncDriver
    {
        public int $folderSyncs = 0;

        public array $syncedFolders = [];

        public function syncFolders(MailAccount $account): array
        {
            $this->folderSyncs++;

            return [];
        }

        public function syncMessages(MailFolder $folder): void
        {
            $this->syncedFolders[] = $folder->getKey();
        }

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }
    };

    app(MailDriverManager::class)->extend('imap', fn () => $spy);

    (new SyncMailAccountJob($mailAccount, mailFolderId: $folder->getKey()))->handle();

    expect($spy->syncedFolders)->toBe([$folder->getKey()])
        ->and($spy->folderSyncs)->toBe(0);
});

test('sync mail account job hands every folder the account it already holds', function (): void {
    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->count(3)->state(['is_active' => true]))
        ->create();

    $spy = new class() implements MailSyncDriver
    {
        public array $accounts = [];

        public function syncFolders(MailAccount $account): array
        {
            return [];
        }

        public function syncMessages(MailFolder $folder): void
        {
            $this->accounts[] = $folder->mailAccount;
        }

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }
    };

    app(MailDriverManager::class)->extend('imap', fn () => $spy);

    (new SyncMailAccountJob($mailAccount))->handle();

    expect($spy->accounts)->toHaveCount(3)
        ->and($spy->accounts[0])->toBe($mailAccount)
        ->and($spy->accounts[1])->toBe($mailAccount)
        ->and($spy->accounts[2])->toBe($mailAccount);
});

test('sync mail account job keeps syncing the remaining folders when one folder fails', function (): void {
    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->count(3)->state(['is_active' => true]))
        ->create();
    $broken = $mailAccount->mailFolders->first();

    $spy = new class() implements MailSyncDriver
    {
        public ?int $brokenId = null;

        public array $syncedFolders = [];

        public function syncFolders(MailAccount $account): array
        {
            return [];
        }

        public function syncMessages(MailFolder $folder): void
        {
            if ($folder->getKey() === $this->brokenId) {
                throw new RuntimeException('Empty response');
            }

            $this->syncedFolders[] = $folder->getKey();
        }

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }
    };
    $spy->brokenId = $broken->getKey();

    app(MailDriverManager::class)->extend('imap', fn () => $spy);

    expect(fn () => (new SyncMailAccountJob($mailAccount))->handle())
        ->toThrow(RuntimeException::class, 'Empty response');

    expect($spy->syncedFolders)->toEqualCanonicalizing(
        $mailAccount->mailFolders->except($broken->getKey())->modelKeys()
    );
});

test('sync mail account job closes the imap client when it is done', function (): void {
    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->state(['is_active' => true]))
        ->create();

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('disconnect')->once();

    (new ReflectionProperty(MailAccount::class, 'imapClient'))->setValue($mailAccount, $client);

    app(MailDriverManager::class)->extend('imap', fn () => new class() implements MailSyncDriver
    {
        public function syncFolders(MailAccount $account): array
        {
            return [];
        }

        public function syncMessages(MailFolder $folder): void {}

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }
    });

    (new SyncMailAccountJob($mailAccount))->handle();

    expect((new ReflectionProperty(MailAccount::class, 'imapClient'))->getValue($mailAccount))->toBeNull();
});

test('sync mail account job closes the imap client even when the sync blows up', function (): void {
    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->state(['is_active' => true]))
        ->create();

    $client = Mockery::mock(Client::class);
    $client->shouldReceive('disconnect')->once();

    (new ReflectionProperty(MailAccount::class, 'imapClient'))->setValue($mailAccount, $client);

    app(MailDriverManager::class)->extend('imap', fn () => new class() implements MailSyncDriver
    {
        public function syncFolders(MailAccount $account): array
        {
            return [];
        }

        public function syncMessages(MailFolder $folder): void
        {
            throw new RuntimeException('imap is gone');
        }

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }
    });

    expect(fn () => (new SyncMailAccountJob($mailAccount))->handle())
        ->toThrow(RuntimeException::class);

    expect((new ReflectionProperty(MailAccount::class, 'imapClient'))->getValue($mailAccount))->toBeNull();
});

test('sync mail account job stops before its timeout and leaves the rest to the next run', function (): void {
    config(['flux.mail.sync_time_budget' => 3000]);

    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->count(3)->state(['is_active' => true]))
        ->create();

    $spy = new class() implements MailSyncDriver, ReportsSyncProgress
    {
        public ?Closure $callback = null;

        public array $stored = [];

        public function syncFolders(MailAccount $account): array
        {
            return [];
        }

        public function syncMessages(MailFolder $folder): void
        {
            foreach ([1, 2, 3] as $uid) {
                $this->stored[] = $folder->getKey() . ':' . $uid;
                $this->travel(20);
                ($this->callback)($uid, 3);
            }
        }

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }

        public function withProgressCallback(?Closure $callback): static
        {
            $this->callback = $callback;

            return $this;
        }

        private function travel(int $minutes): void
        {
            Carbon\Carbon::setTestNow(now()->addMinutes($minutes));
        }
    };

    app(MailDriverManager::class)->extend('imap', fn () => $spy);

    (new SyncMailAccountJob($mailAccount))->handle();

    expect($spy->stored)->toBe([
        $mailAccount->mailFolders->first()->getKey() . ':1',
        $mailAccount->mailFolders->first()->getKey() . ':2',
        $mailAccount->mailFolders->first()->getKey() . ':3',
    ]);
});

function unreachableMailDriver(Throwable $exception): MailSyncDriver
{
    return new class($exception) implements MailSyncDriver
    {
        public bool $fail = true;

        public function __construct(public Throwable $exception) {}

        public function syncFolders(MailAccount $account): array
        {
            if ($this->fail) {
                throw $this->exception;
            }

            return [];
        }

        public function syncMessages(MailFolder $folder): void {}

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }
    };
}

test('sync mail account job logs an unreachable mail server as a warning instead of failing', function (Throwable $exception): void {
    Exceptions::fake();
    Log::spy();
    $mailAccount = MailAccount::factory()->create();

    app(MailDriverManager::class)->extend('imap', fn () => unreachableMailDriver($exception));

    (new SyncMailAccountJob($mailAccount))->handle();

    Exceptions::assertNothingReported();
    Log::shouldHaveReceived('warning')->once();
})->with([
    'connection failed' => fn () => new ConnectionFailedException('connection failed'),
    'login before the server is ready' => fn () => new ImapServerErrorException('NO [AUTHENTICATIONFAILED] Authentication failed.'),
    'broken pipe' => fn () => new ErrorException('fwrite(): SSL: Broken pipe', 0, E_WARNING, (new ReflectionClass(Client::class))->getFileName()),
]);

test('sync mail account job fails once the mail server stays unreachable for half an hour', function (): void {
    $mailAccount = MailAccount::factory()->create();

    app(MailDriverManager::class)->extend(
        'imap',
        fn () => unreachableMailDriver(new ConnectionFailedException('connection failed'))
    );

    (new SyncMailAccountJob($mailAccount))->handle();

    $this->travel(29)->minutes();
    (new SyncMailAccountJob($mailAccount))->handle();

    $this->travel(2)->minutes();
    expect(fn () => (new SyncMailAccountJob($mailAccount))->handle())
        ->toThrow(ConnectionFailedException::class);
});

test('sync mail account job starts counting the outage again after a successful run', function (): void {
    $mailAccount = MailAccount::factory()->create();
    $driver = unreachableMailDriver(new ConnectionFailedException('connection failed'));

    app(MailDriverManager::class)->extend('imap', fn () => $driver);

    (new SyncMailAccountJob($mailAccount))->handle();

    $this->travel(20)->minutes();
    $driver->fail = false;
    (new SyncMailAccountJob($mailAccount))->handle();

    $this->travel(20)->minutes();
    $driver->fail = true;

    expect(fn () => (new SyncMailAccountJob($mailAccount))->handle())->not->toThrow(Throwable::class);
});

test('sync mail account job stops at the first folder when the mail server goes away', function (): void {
    Exceptions::fake();
    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->count(3)->state(['is_active' => true]))
        ->create();

    $spy = new class() implements MailSyncDriver
    {
        public int $attempts = 0;

        public function syncFolders(MailAccount $account): array
        {
            return [];
        }

        public function syncMessages(MailFolder $folder): void
        {
            $this->attempts++;

            throw new ConnectionFailedException('connection failed');
        }

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }
    };

    app(MailDriverManager::class)->extend('imap', fn () => $spy);

    (new SyncMailAccountJob($mailAccount))->handle();

    expect($spy->attempts)->toBe(1);
    Exceptions::assertNothingReported();
});

test('sync mail account job keeps the outage running while the account is paused', function (): void {
    $mailAccount = MailAccount::factory()->create();
    $driver = unreachableMailDriver(new ConnectionFailedException('connection failed'));

    app(MailDriverManager::class)->extend('imap', fn () => $driver);

    (new SyncMailAccountJob($mailAccount))->handle();

    $this->travel(10)->minutes();
    $driver->fail = false;
    $mailAccount->forceFill(['failed_logins' => MailAccount::MAX_FAILED_LOGINS]);
    (new SyncMailAccountJob($mailAccount))->handle();

    $this->travel(21)->minutes();
    $driver->fail = true;
    $mailAccount->forceFill(['failed_logins' => 0]);

    expect(fn () => (new SyncMailAccountJob($mailAccount))->handle())
        ->toThrow(ConnectionFailedException::class);
});

test('sync mail account job does not grant a new grace period to an outage older than a day', function (): void {
    $mailAccount = MailAccount::factory()->create();

    app(MailDriverManager::class)->extend(
        'imap',
        fn () => unreachableMailDriver(new ConnectionFailedException('connection failed'))
    );

    (new SyncMailAccountJob($mailAccount))->handle();

    $this->travel(1)->days();
    $this->travel(1)->minutes();

    expect(fn () => (new SyncMailAccountJob($mailAccount))->handle())
        ->toThrow(ConnectionFailedException::class);
});

test('sync mail account job reports an earlier folder error when the mail server goes away afterwards', function (): void {
    Exceptions::fake();
    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->count(2)->state(['is_active' => true]))
        ->create();

    app(MailDriverManager::class)->extend('imap', fn () => new class() implements MailSyncDriver
    {
        public int $calls = 0;

        public function syncFolders(MailAccount $account): array
        {
            return [];
        }

        public function syncMessages(MailFolder $folder): void
        {
            throw $this->calls++ === 0
                ? new RuntimeException('Empty response')
                : new ConnectionFailedException('connection failed');
        }

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }
    });

    (new SyncMailAccountJob($mailAccount))->handle();

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Empty response');
});

function chunkedSyncSpy(): MailSyncDriver
{
    return new class() implements MailSyncDriver, ReportsSyncProgress
    {
        public ?Closure $callback = null;

        public int $folderSyncs = 0;

        public array $stored = [];

        public array $syncedFolders = [];

        public ?Closure $afterStore = null;

        public ?Closure $beforeFolder = null;

        public function syncFolders(MailAccount $account): array
        {
            $this->folderSyncs++;

            return [];
        }

        public function syncMessages(MailFolder $folder): void
        {
            $this->syncedFolders[] = $folder->getKey();

            if ($this->beforeFolder) {
                ($this->beforeFolder)($folder);
            }

            foreach ([1, 2, 3] as $uid) {
                if (in_array($folder->getKey() . ':' . $uid, $this->stored, true)) {
                    continue;
                }

                $this->stored[] = $folder->getKey() . ':' . $uid;
                Carbon\Carbon::setTestNow(now()->addMinutes(2));

                if ($this->afterStore) {
                    ($this->afterStore)();
                }

                ($this->callback)($uid, 3);
            }
        }

        public function testConnection(MailAccount $account): bool
        {
            return true;
        }

        public function withProgressCallback(?Closure $callback): static
        {
            $this->callback = $callback;

            return $this;
        }
    };
}

test('sync mail account job hands the rest of a long sync to follow-up jobs that resume at the folder it stopped in', function (): void {
    config(['flux.mail.sync_time_budget' => 300, 'queue.default' => 'sync']);

    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->count(3)->state(['is_active' => true]))
        ->create();
    $folders = $mailAccount->mailFolders()->orderBy('id')->pluck('id');

    $spy = chunkedSyncSpy();
    app(MailDriverManager::class)->extend('imap', fn () => $spy);
    $jobs = 0;
    Queue::before(function () use (&$jobs): void {
        $jobs++;
    });

    SyncMailAccountJob::dispatchSync($mailAccount);

    expect($spy->stored)->toBe(
        $folders->flatMap(fn (int $id) => [$id . ':1', $id . ':2', $id . ':3'])->all()
    )
        ->and($jobs)->toBe(4)
        ->and($spy->folderSyncs)->toBe(1)
        ->and($spy->syncedFolders)->toBe([
            $folders[0],
            $folders[0],
            $folders[1],
            $folders[1],
            $folders[2],
            $folders[2],
        ]);
});

test('sync mail account job stops at once when the queue is paused for maintenance and queues no follow-up', function (): void {
    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->count(3)->state(['is_active' => true]))
        ->create();

    $spy = chunkedSyncSpy();
    $spy->afterStore = fn () => Queue::pauseAll();
    app(MailDriverManager::class)->extend('imap', fn () => $spy);

    $jobs = 0;
    Queue::before(function () use (&$jobs): void {
        $jobs++;
    });

    try {
        SyncMailAccountJob::dispatchSync($mailAccount);
    } finally {
        Queue::resumeAll();
    }

    expect($spy->stored)->toHaveCount(1)
        ->and($jobs)->toBe(1);
});

test('sync mail account job gets through at least one folder per run so a spent budget cannot stall the account', function (): void {
    config(['flux.mail.sync_time_budget' => 0, 'queue.default' => 'sync']);

    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->count(2)->state(['is_active' => true]))
        ->create();
    $folders = $mailAccount->mailFolders()->orderBy('id')->pluck('id');

    $spy = chunkedSyncSpy();
    app(MailDriverManager::class)->extend('imap', fn () => $spy);

    SyncMailAccountJob::dispatchSync($mailAccount);

    expect($spy->stored)->toBe(
        $folders->flatMap(fn (int $id) => [$id . ':1', $id . ':2', $id . ':3'])->all()
    );
});

test('sync mail account job does not list the folders when the queue is already paused', function (): void {
    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->state(['is_active' => true]))
        ->create();

    $spy = chunkedSyncSpy();
    app(MailDriverManager::class)->extend('imap', fn () => $spy);

    Queue::pauseAll();

    try {
        SyncMailAccountJob::dispatchSync($mailAccount);
    } finally {
        Queue::resumeAll();
    }

    expect($spy->folderSyncs)->toBe(0)
        ->and($spy->stored)->toBe([]);
});

test('sync mail account job still hands over the remaining folders after a folder failed', function (): void {
    config(['flux.mail.sync_time_budget' => 0, 'queue.default' => 'sync']);
    Exceptions::fake();

    $mailAccount = MailAccount::factory()
        ->has(MailFolder::factory()->count(2)->state(['is_active' => true]))
        ->create();
    $folders = $mailAccount->mailFolders()->orderBy('id')->pluck('id');

    $spy = chunkedSyncSpy();
    $spy->beforeFolder = function (MailFolder $folder) use ($folders): void {
        if ($folder->getKey() === $folders[0]) {
            throw new RuntimeException('Empty response');
        }
    };
    app(MailDriverManager::class)->extend('imap', fn () => $spy);

    SyncMailAccountJob::dispatchSync($mailAccount);

    expect($spy->stored)->toBe([$folders[1] . ':1', $folders[1] . ':2', $folders[1] . ':3']);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Empty response');
});

test('sync mail account job queued before the folder parameters existed still runs as a full sync', function (): void {
    $account = MailAccount::factory()->create();

    // The payload a queued job carried before mailFolderId and resumeAtFolderId were added.
    $payload = sprintf(
        'O:31:"FluxErp\Jobs\SyncMailAccountJob":2:{s:44:"%1$sFluxErp\Jobs\SyncMailAccountJob%1$smailAccount";'
        . 'O:45:"Illuminate\Contracts\Database\ModelIdentifier":5:{s:5:"class";s:26:"FluxErp\Models\MailAccount";'
        . 's:2:"id";i:%2$d;s:9:"relations";a:0:{}s:10:"connection";N;s:15:"collectionClass";N;}'
        . 's:11:"onlyFolders";b:0;}',
        "\0",
        $account->getKey()
    );

    $job = unserialize($payload);

    expect($job->onlyFolders)->toBeFalse()
        ->and($job->mailFolderId)->toBeNull()
        ->and($job->resumeAtFolderId)->toBeNull();
});
