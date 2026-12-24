<?php

declare(strict_types=1);

use RawPHP\Warp\Db\SnapshotDatabaseManager;
use RawPHP\Warp\Db\SnapshotKey;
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

    $key = SnapshotKey::compute([], $binaries->version(), 'app_test', ['/nonexistent/build']);
    Dirs::ensure($this->tmp.'/snapshots/'.substr($key, 0, 16).'/datadir');
});

afterEach(function () {
    SnapshotDatabaseManager::shutdown();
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
