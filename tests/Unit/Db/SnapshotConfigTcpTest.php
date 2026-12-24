<?php

declare(strict_types=1);

use RawPHP\Warp\Db\SnapshotConfig;

const WARP_DB_TCP_TEST_VARS = ['WARP_DB_TCP', 'WARP_DB_RUNTIME_DIR', 'WARP_DB_SLOTS_DIR'];

beforeEach(function () {
    $this->savedEnv = [];
    foreach (WARP_DB_TCP_TEST_VARS as $var) {
        $this->savedEnv[$var] = getenv($var);
        putenv($var);
    }

    config()->set('database.connections.mysql', ['driver' => 'mysql', 'database' => 'app_test']);
    config()->set('database.default', 'mysql');
    config()->set('warp.db', []);

    $this->resolve = fn (?bool $socketsWork = null): SnapshotConfig => SnapshotConfig::fromApplication(
        $this->app,
        $socketsWork === null ? null : static fn (): bool => $socketsWork,
    );
});

afterEach(function () {
    foreach ($this->savedEnv ?? [] as $var => $value) {
        putenv($value === false ? $var : $var.'='.$value);
    }
});

it('uses TCP only where a Unix socket cannot be created, when WARP_DB_TCP is unset', function (?string $unset) {
    if ($unset !== null) {
        putenv('WARP_DB_TCP='.$unset);
    }

    expect(($this->resolve)(false)->tcp)->toBeTrue()
        ->and(($this->resolve)(true)->tcp)->toBeFalse();
})->with(['unset' => [null], 'empty' => ['']]);

it('lets WARP_DB_TCP decide over what the machine allows', function (string $value, bool $tcp) {
    putenv('WARP_DB_TCP='.$value);

    expect(($this->resolve)($tcp)->tcp)->toBe($tcp);
})->with([['1', true], ['on', true], ['true', true], ['0', false], ['off', false], ['false', false]]);

it('rejects any other WARP_DB_TCP value', function () {
    putenv('WARP_DB_TCP=yes');
    ($this->resolve)();
})->throws(RuntimeException::class, "[warp] WARP_DB_TCP must be 1 or 0, got 'yes'");

it('detects what this machine allows', function () {
    $path = sys_get_temp_dir().'/warp-'.bin2hex(random_bytes(3)).'.sock';
    $server = @stream_socket_server('unix://'.$path);

    if ($server !== false) {
        fclose($server);
        unlink($path);
    }

    expect(($this->resolve)()->tcp)->toBe($server === false);
});

it('takes a refused socket() for a machine without Unix sockets', function () {
    // Out of file descriptors, socket() itself fails, as it does in a sandbox that closes AF_UNIX.
    $probe = proc_open(['sh', '-c', 'ulimit -n 32 && exec "$0" "$@"', PHP_BINARY, '-r', <<<'PHP'
        require $argv[1];
        $works = (new ReflectionMethod(RawPHP\Warp\Db\SnapshotConfig::class, 'unixSocketsWork'))->getClosure();
        $before = $works();
        while (($handle = @fopen('/dev/null', 'r')) !== false) { $handles[] = $handle; }
        echo json_encode([$before, $works()]);
        PHP, '--', dirname(__DIR__, 3).'/vendor/autoload.php'], [1 => ['pipe', 'w']], $pipes);
    $answers = json_decode((string) stream_get_contents($pipes[1]));
    proc_close($probe);

    // The first answer is this machine's own; the second must be "no" on every machine.
    expect($answers)->toBe([! ($this->resolve)()->tcp, false]);
});

it('keeps the runtime dir and slots inside the app in TCP mode', function () {
    $config = ($this->resolve)(false);

    expect($config->runtimeDir)->toBe($this->app->basePath('.warp/run'))
        ->and($config->slotsDir)->toBe($this->app->basePath('.warp/run/slots'));
});

it('keeps the 0.8.0 directories in socket mode', function () {
    $config = ($this->resolve)(true);

    expect($config->runtimeDir)->toBe('/tmp/warp-db')
        ->and($config->slotsDir)->toBe('/tmp/warp-db-slots');
});

it('lets WARP_DB_RUNTIME_DIR and warp.db.runtime_dir win in TCP mode, and the slots follow', function () {
    config()->set('warp.db.runtime_dir', '/configured');
    expect(($this->resolve)(false)->runtimeDir)->toBe('/configured')
        ->and(($this->resolve)(false)->slotsDir)->toBe('/configured/slots');

    putenv('WARP_DB_RUNTIME_DIR=/from-env');
    expect(($this->resolve)(false)->runtimeDir)->toBe('/from-env')
        ->and(($this->resolve)(false)->slotsDir)->toBe('/from-env/slots');
});

it('lets WARP_DB_SLOTS_DIR win over warp.db.slots_dir', function (bool $socketsWork) {
    config()->set('warp.db.slots_dir', '/configured');
    expect(($this->resolve)($socketsWork)->slotsDir)->toBe('/configured');

    putenv('WARP_DB_SLOTS_DIR=/from-env');
    expect(($this->resolve)($socketsWork)->slotsDir)->toBe('/from-env');
})->with(['socket mode' => [true], 'TCP mode' => [false]]);
