<?php

use FluxErp\FluxServiceProvider;
use FluxErp\Support\Database\WebSelectTimeLimit;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Pdo\Mysql;
use function Livewire\invade;

const SELECT_TIME_LIMIT_SLOW_QUERY = 'select sleep(1.5) as slept from (select 1 as n union all select 2) as numbers';

beforeEach(function (): void {
    config([
        'flux.database.web_select_time_limit' => 1,
        'database.connections.web_limit' => config('database.connections.' . config('database.default')),
    ]);

    Artisan::command('select-time-limit:probe {--fail} {--job}', function (): void {
        if ($this->option('job')) {
            dispatch_sync(new SelectTimeLimitProbe());

            return;
        }

        SelectTimeLimitProbe::$seen[] = selectTimeLimit();

        throw_if($this->option('fail'), RuntimeException::class, 'Probe failed');
    });
    app(Kernel::class)->rerouteSymfonyCommandEvents();

    invade(app())->isRunningInConsole = false;
});

afterEach(function (): void {
    invade(app())->isRunningInConsole = true;

    DB::purge('web_limit');
});

function selectTimeLimit(bool $useReadPdo = true): int
{
    return (int) DB::connection('web_limit')
        ->selectOne('select @@session.max_execution_time as value', [], $useReadPdo)
        ->value;
}

function selectTimeLimitServerDefault(): int
{
    return (int) DB::scalar('select @@global.max_execution_time');
}

function selectTimeLimitOnMariaDb(): bool
{
    return DB::connection()->isMaria();
}

test('a select of a web request is aborted at the limit', function (): void {
    expect(fn () => DB::connection('web_limit')->select(SELECT_TIME_LIMIT_SLOW_QUERY))
        ->toThrow(QueryException::class, 'maximum statement execution time exceeded');
})->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('the limit survives a reconnect', function (): void {
    expect(selectTimeLimit())->toBe(1000);

    DB::connection('web_limit')->reconnect();
    expect(selectTimeLimit())->toBe(1000);

    DB::disconnect('web_limit');
    expect(selectTimeLimit())->toBe(1000);

    $connectionId = DB::connection('web_limit')->selectOne('select connection_id() as id')->id;
    DB::connection()->statement('kill ' . $connectionId);
    expect(selectTimeLimit())->toBe(1000);
})->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('read and write connections are both limited', function (): void {
    config([
        'database.connections.web_limit.read' => ['host' => [config('database.connections.web_limit.host')]],
        'database.connections.web_limit.write' => ['host' => [config('database.connections.web_limit.host')]],
    ]);

    expect(DB::connection('web_limit')->getPdo())->not->toBe(DB::connection('web_limit')->getReadPdo())
        ->and(selectTimeLimit())->toBe(1000)
        ->and(selectTimeLimit(useReadPdo: false))->toBe(1000);
})->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('a connection opened before the provider boots is limited', function (): void {
    DB::purge('web_limit');
    invade(app())->isRunningInConsole = true;
    expect(selectTimeLimit())->toBe(selectTimeLimitServerDefault());
    invade(app())->isRunningInConsole = false;

    invade(new FluxServiceProvider(app()))->bootWebSelectTimeLimit();

    expect(selectTimeLimit())->toBe(1000);
})->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('resolving a connection does not open it', function (): void {
    config(['database.connections.web_limit.port' => 1]);

    expect(DB::connection('web_limit')->getRawPdo())->toBeInstanceOf(Closure::class);
});

test('the console is never limited', function (): void {
    invade(app())->isRunningInConsole = true;

    expect(selectTimeLimit())->toBe(selectTimeLimitServerDefault())
        ->and(DB::connection('web_limit')->select(SELECT_TIME_LIMIT_SLOW_QUERY))->toHaveCount(2);
})->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('a limit of zero leaves the connection alone', function (): void {
    config([
        'flux.database.web_select_time_limit' => 0,
        'database.connections.web_limit.options' => [
            Mysql::ATTR_INIT_COMMAND => 'SET SESSION max_execution_time = 7000',
        ],
    ]);

    expect(selectTimeLimit())->toBe(7000);
})->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('a stricter limit of the server wins and jobs get the server default', function (): void {
    config(['flux.database.web_select_time_limit' => 1000]);
    $serverDefault = selectTimeLimitServerDefault();
    DB::statement('set global max_execution_time = 900000');

    try {
        SelectTimeLimitProbe::$seen = [];
        dispatch_sync(new SelectTimeLimitProbe());

        expect(selectTimeLimit())->toBe(900000)
            ->and(SelectTimeLimitProbe::$seen)->toBe([900000]);

        config(['flux.database.web_select_time_limit' => 800]);
        DB::purge('web_limit');

        expect(selectTimeLimit())->toBe(800000);
    } finally {
        DB::statement('set global max_execution_time = ' . $serverDefault);
    }
})->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('limiting an open connection keeps its transaction', function (): void {
    invade(app())->isRunningInConsole = true;
    DB::connection('web_limit')->beginTransaction();
    invade(app())->isRunningInConsole = false;

    app(WebSelectTimeLimit::class)->apply(DB::connection('web_limit'));

    expect(DB::connection('web_limit')->transactionLevel())->toBe(1)
        ->and(selectTimeLimit())->toBe(1000);

    DB::connection('web_limit')->rollBack();
})->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('a mariadb server behind the mysql driver is left alone', function (): void {
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->once()->andReturn('11.4.2-MariaDB');
    $pdo->shouldNotReceive('exec');

    app(WebSelectTimeLimit::class)->apply(new MySqlConnection($pdo, config: ['driver' => 'mysql']));
});

test('a rejected limit is reported and keeps the connection usable', function (string $message, int $reported): void {
    Exceptions::fake();
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->andReturn('8.0.46');
    $pdo->shouldReceive('exec')->once()->andThrow(new PDOException($message));

    app(WebSelectTimeLimit::class)->apply(new MySqlConnection($pdo, config: ['driver' => 'mysql']));

    Exceptions::assertReportedCount($reported);
})->with([
    'rejected' => ['Unknown system variable', 1],
    'lost connection' => ['MySQL server has gone away', 0],
]);

test('a report that queries the database while it connects does not recurse', function (): void {
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->andReturn('8.0.46');
    $pdo->shouldReceive('exec')->andThrow(new PDOException('Unknown system variable'));

    $connection = new MySqlConnection(fn () => $pdo, config: ['driver' => 'mysql']);
    $reports = 0;
    app(ExceptionHandler::class)->reportable(function (PDOException $exception) use ($connection, &$reports): bool {
        if (++$reports < 5) {
            $connection->getPdo();
        }

        return false;
    });

    app(WebSelectTimeLimit::class)->apply($connection);

    expect($connection->getPdo())->toBe($pdo)
        ->and($reports)->toBe(1);
});

test('the debug page stays in place', function (): void {
    config(['app.debug' => true]);
    Route::get('slow-select', fn () => DB::connection('web_limit')->select(SELECT_TIME_LIMIT_SLOW_QUERY));

    $this->getJson('slow-select')
        ->assertStatus(500)
        ->assertJsonPath('exception', QueryException::class);
})->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('jobs and commands inside a web request run without the limit', function (Closure $run): void {
    expect(selectTimeLimit())->toBe(1000);

    SelectTimeLimitProbe::$seen = [];
    $run();

    expect(SelectTimeLimitProbe::$seen)->toBe([selectTimeLimitServerDefault()])
        ->and(selectTimeLimit())->toBe(1000);
})->with([
    'job' => fn () => dispatch_sync(new SelectTimeLimitProbe()),
    'failing job' => fn () => rescue(fn () => dispatch_sync(new SelectTimeLimitProbe(fails: true)), report: false),
    'command' => fn () => Artisan::call('select-time-limit:probe'),
    'failing command' => fn () => rescue(
        fn () => Artisan::call('select-time-limit:probe', ['--fail' => true]),
        report: false
    ),
    'job inside a command' => fn () => Artisan::call('select-time-limit:probe', ['--job' => true]),
])->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('a connection opened by a job inside a web request is limited afterwards', function (): void {
    SelectTimeLimitProbe::$seen = [];
    dispatch_sync(new SelectTimeLimitProbe());

    expect(SelectTimeLimitProbe::$seen)->toBe([selectTimeLimitServerDefault()])
        ->and(selectTimeLimit())->toBe(1000);
})->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('mariadb keeps working without a limit', function (string $driver): void {
    config(['database.connections.web_limit.driver' => $driver]);

    expect(DB::connection('web_limit')->select(SELECT_TIME_LIMIT_SLOW_QUERY))->toHaveCount(2);
})->with(['mysql', 'mariadb'])->skip(fn () => ! selectTimeLimitOnMariaDb(), 'Needs a MariaDB server');

test('an aborted select answers with a clear message and is still reported', function (string $uri): void {
    Exceptions::fake();
    config(['app.debug' => false]);
    Route::get('slow-select', fn () => DB::connection('web_limit')->select(SELECT_TIME_LIMIT_SLOW_QUERY));
    Route::get('slow-select-view', fn () => Blade::render(
        '@php(Illuminate\Support\Facades\DB::connection("web_limit")->select($sql))',
        ['sql' => SELECT_TIME_LIMIT_SLOW_QUERY]
    ));

    $message = 'The query took too long and was stopped. Please narrow down your selection and try again.';

    $this->getJson($uri)->assertStatus(503)->assertExactJson(['message' => __($message)]);
    $this->get($uri)->assertStatus(503)->assertSee(__($message));

    Exceptions::assertReportedCount(2);
})->with(['slow-select', 'slow-select-view'])
    ->skip(fn () => selectTimeLimitOnMariaDb(), 'MariaDB has no limit for selects only');

test('other query errors keep their response', function (): void {
    config(['app.debug' => false]);
    Route::get('broken-select', fn () => DB::connection('web_limit')->select('select * from missing_table'));

    $this->getJson('broken-select')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
});

class SelectTimeLimitProbe implements ShouldQueue
{
    use Queueable;

    public static array $seen = [];

    public function __construct(public bool $fails = false) {}

    public function handle(): void
    {
        static::$seen[] = selectTimeLimit();

        throw_if($this->fails, RuntimeException::class, 'Probe failed');
    }
}
