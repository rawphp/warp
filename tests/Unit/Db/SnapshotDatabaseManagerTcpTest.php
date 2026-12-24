<?php

declare(strict_types=1);

use RawPHP\Warp\Db\MysqldServer;
use RawPHP\Warp\Db\SnapshotDatabaseManager;
use RawPHP\Warp\Db\SnapshotKey;
use RawPHP\Warp\Db\UnstoppableMysqld;
use RawPHP\Warp\Support\Dirs;
use RawPHP\Warp\Tests\Fixtures\FakeMysqld;

/** WARP_DB_TCP=1 on a stand-in mysqld, with the golden snapshot already on disk. */
beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/warp-mgr-tcp-'.bin2hex(random_bytes(4));
    $binaries = FakeMysqld::write($this->tmp);
    $vars = [
        'WARP_DB_TCP' => '1',
        'WARP_DB_MYSQLD' => $binaries->mysqld,
        'WARP_DB_RUNTIME_DIR' => $this->tmp.'/run',
        'WARP_DB_SLOTS_DIR' => $this->tmp.'/slots',
        'WARP_DB_SNAPSHOT_DIR' => $this->tmp.'/snapshots',
    ];
    $this->savedEnv = [];
    foreach ($vars as $var => $value) {
        $this->savedEnv[$var] = getenv($var);
        putenv($var.'='.$value);
    }

    config()->set('database.connections.app', ['driver' => 'mysql', 'host' => 'db.invalid', 'port' => 3306, 'database' => 'app_test']);
    config()->set('warp.db', [
        'connection' => 'app',
        'hash_paths' => [],
        // The snapshot is there, so nothing may build one.
        'build_command' => ['/nonexistent/build'],
        'max_servers' => 1,
    ]);

    /** Refuse every signal, as AppArmor does to a sandbox. */
    $this->unkillable = [];
    $this->refuseSignals = fn () => MysqldServer::installTestSignal(function ($process): bool {
        $this->unkillable[(int) $process] = $process;

        return false;
    });
    $this->applyAgain = fn () => SnapshotDatabaseManager::apply($this->app);
    $this->serversStarted = fn (): int => count(file($this->tmp.'/started'));

    $key = SnapshotKey::compute([], $binaries->version(), 'app_test', ['/nonexistent/build']);
    Dirs::ensure($this->tmp.'/snapshots/'.substr($key, 0, 16).'/datadir');
});

afterEach(function () {
    MysqldServer::installTestSignal(null);
    SnapshotDatabaseManager::shutdown();
    // A failure to stop a mysqld lasts for the process, and so would outlive this test.
    (fn () => self::$unstoppable = null)->bindTo(null, SnapshotDatabaseManager::class)();
    foreach ($this->unkillable ?? [] as $process) {
        proc_terminate($process, 9);
        proc_close($process);
    }
    foreach ($this->savedEnv ?? [] as $var => $value) {
        putenv($value === false ? $var : $var.'='.$value);
    }
    if (isset($this->tmp)) {
        Dirs::delete($this->tmp);
    }
});

it('leaves the tests no way to another server when the snapshot already exists', function () {
    // With the snapshot built, no build target check runs that could refuse these.
    config()->set('database.connections.app', [
        ...config('database.connections.app'),
        'url' => 'mysql://db.invalid/production',
        'read' => ['host' => 'replica.invalid'],
        'write' => ['host' => 'primary.invalid'],
        'direct' => ['host' => 'direct.invalid'],
    ]);

    SnapshotDatabaseManager::apply($this->app);

    expect(config('database.connections.app'))->toBe([
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => config('database.connections.app.port'),
        'database' => 'app_test',
        'unix_socket' => '',
        'username' => 'root',
        'password' => '',
    ])
        ->and(config('database.connections.app.port'))->toBeInt()->not->toBe(3306);
});

it('starts no second mysqld after one it could not stop', function (Closure $fail) {
    $first = null;

    try {
        $fail->call($this);
    } catch (Throwable $first) {
    }

    expect($first)->toBeInstanceOf(UnstoppableMysqld::class)
        ->and(SnapshotDatabaseManager::provisioned())->toBeFalse()
        // Every later test in this process calls apply() too, and fails in the same words.
        ->and($this->applyAgain)->toThrow(UnstoppableMysqld::class, $first->getMessage())
        ->and($this->applyAgain)->toThrow(UnstoppableMysqld::class, $first->getMessage())
        ->and(($this->serversStarted)())->toBe(1);
})->with([
    'at its start' => [function () {
        // Refused from the moment the fake is up: before exec, signals still get through.
        MysqldServer::installTestSignal(function ($process): bool {
            $this->unkillable[(int) $process] = $process;

            return ! is_file($this->tmp.'/started');
        });
        ($this->applyAgain)();
    }],
    'on a recycle' => [function () {
        ($this->applyAgain)();
        ($this->refuseSignals)();
        SnapshotDatabaseManager::recycle($this->app);
    }],
    'at the shutdown' => [function () {
        ($this->applyAgain)();
        ($this->refuseSignals)();
        SnapshotDatabaseManager::shutdown();
    }],
    'at a shutdown that cannot clean up either' => [function () {
        ($this->applyAgain)();
        ($this->refuseSignals)();
        Dirs::installTestBeforeFsOp(static fn () => throw new RuntimeException('directory not empty'));

        try {
            SnapshotDatabaseManager::shutdown();
        } finally {
            Dirs::installTestBeforeFsOp(null);
        }
    }],
]);

it('still starts a new mysqld after a failure that left none behind', function () {
    ($this->applyAgain)();
    $datadir = glob($this->tmp.'/snapshots/*/datadir')[0];
    rename($datadir, $datadir.'-gone');
    expect(fn () => SnapshotDatabaseManager::recycle($this->app))->toThrow(RuntimeException::class, 'clone source missing');
    rename($datadir.'-gone', $datadir);

    ($this->applyAgain)();

    expect(($this->serversStarted)())->toBe(2)
        ->and(SnapshotDatabaseManager::provisioned())->toBeTrue();
});
