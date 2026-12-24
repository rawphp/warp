<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use RawPHP\Warp\Db\SnapshotDatabaseManager;
use RawPHP\Warp\Support\Dirs;
use RawPHP\Warp\Tests\Fixtures\BuildApp;

const WARP_MANAGER_TCP_VARS = ['WARP_DB_TCP', 'WARP_DB_RUNTIME_DIR', 'WARP_DB_SLOTS_DIR', 'WARP_DB_SNAPSHOT_DIR'];

/** WARP_DB_TCP=1 end to end: golden build, build subprocess, worker, Laravel connection. */
beforeEach(function () {
    if (! mysqldAvailable()) {
        $this->markTestSkipped('mysqld not found — install MySQL 8 or set WARP_DB_MYSQLD');
    }
    if (! extension_loaded('pdo_mysql')) {
        $this->markTestSkipped('pdo_mysql not loaded');
    }

    $this->savedEnv = [];
    foreach (WARP_MANAGER_TCP_VARS as $var) {
        $this->savedEnv[$var] = getenv($var);
        putenv($var);
    }
    putenv('WARP_DB_TCP=1');

    // The runtime and slots dirs are left at their defaults, inside this app.
    $this->tmp = sys_get_temp_dir().'/warp-mgr-tcp-'.bin2hex(random_bytes(4));
    BuildApp::write($this->tmp, name: 'warp_it');
    $this->originalBase = $this->app->basePath();
    $this->app->setBasePath($this->tmp);

    // Every key here but driver and database would lead TCP connections elsewhere.
    config()->set('database.connections.warp_it', [
        'driver' => 'mysql',
        'url' => 'mysql://nobody:wrong@db.invalid:3306/production',
        'read' => ['host' => ['replica.invalid']],
        'write' => ['host' => ['primary.invalid']],
        'host' => 'db.invalid',
        'port' => 3306,
        'unix_socket' => '/nonexistent/mysql.sock',
        'database' => 'warp_it',
        'username' => 'nobody',
        'password' => 'wrong',
    ]);
    config()->set('database.default', 'warp_it');
    // The default build command: the app's own `artisan migrate --force`.
    config()->set('warp.db', ['max_servers' => 1]);
});

afterEach(function () {
    SnapshotDatabaseManager::shutdown();
    foreach ($this->savedEnv ?? [] as $var => $value) {
        putenv($value === false ? $var : $var.'='.$value);
    }
    if (isset($this->originalBase)) {
        $this->app->setBasePath($this->originalBase);
    }
    if (isset($this->tmp)) {
        Dirs::delete($this->tmp);
    }
});

it('serves Laravel queries from a clone on loopback, recycles it, and keeps every file inside the app', function () {
    SnapshotDatabaseManager::apply($this->app);

    $served = fn (): array => (array) DB::selectOne('SELECT @@port AS port, @@socket AS socket, @@datadir AS datadir');
    $workerDir = glob($this->tmp.'/.warp/run/w*', GLOB_ONLYDIR)[0];

    expect(config('database.connections.warp_it'))->toMatchArray([
        'host' => '127.0.0.1',
        'unix_socket' => '',
        'database' => 'warp_it',
        'username' => 'root',
        'password' => '',
    ])
        ->and($served())->toBe([
            'port' => config('database.connections.warp_it.port'),
            'socket' => '',
            'datadir' => $workerDir.'/datadir/',
        ])
        ->and(DB::table('migrations')->count())->toBe(1)
        ->and(DB::table('marks')->count())->toBe(0)
        ->and(is_file($this->tmp.'/.warp/run/slots/slot-0.lock'))->toBeTrue()
        ->and(glob($this->tmp.'/.warp/run/warp-build-*.log'))->toHaveCount(1);

    DB::table('marks')->insert(['id' => 1]);
    SnapshotDatabaseManager::recycle($this->app);

    // The new server has a port of its own; the connection must have followed it.
    expect($served()['port'])->toBe(config('database.connections.warp_it.port'))
        ->and(DB::table('marks')->count())->toBe(0);

    DB::purge('warp_it');
    SnapshotDatabaseManager::shutdown();
    expect(glob($this->tmp.'/.warp/run/w*', GLOB_ONLYDIR))->toBe([]);
});

it('migrates nothing when the app would take the build to another server', function () {
    // The app's own mysqld stand-in: it must not see so much as a connection.
    $real = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($real, false), ':'), 1);
    BuildApp::write($this->tmp, BuildApp::WIRED."\n'url' => env('MYSQL_URL'),", "MYSQL_URL=mysql://root@127.0.0.1:{$port}/production", 'warp_it');
    // The stand-in never answers: a migrate that did reach it has to give up, not hang the suite.
    config()->set('warp.db.build_command', [PHP_BINARY, '-d', 'mysqlnd.net_read_timeout=3', 'artisan', 'migrate', '--force']);

    expect(fn () => SnapshotDatabaseManager::apply($this->app))
        ->toThrow(RuntimeException::class, "'warp_it' goes to 127.0.0.1:{$port}")
        ->and(@stream_socket_accept($real, 0))->toBeFalse()
        ->and(glob($this->tmp.'/.warp/snapshots/*/datadir'))->toBe([]);
});
