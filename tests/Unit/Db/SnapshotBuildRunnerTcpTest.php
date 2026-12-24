<?php

declare(strict_types=1);

use RawPHP\Warp\Db\SnapshotBuildRunner;
use RawPHP\Warp\Db\SnapshotConfig;
use RawPHP\Warp\Support\Dirs;

beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/warp-build-tcp-'.bin2hex(random_bytes(4));
    Dirs::ensure($this->tmp);
    $this->out = $this->tmp.'/env.json';

    // What the developer's shell says; the build must not follow it to a real server.
    $this->parentEnv = ['DB_HOST' => 'real.example', 'DB_PORT' => '3306', 'DB_URL' => 'mysql://real.example/app'];
    foreach ($this->parentEnv as $name => $value) {
        putenv($name.'='.$value);
    }

    /** @return array<string, string> the environment the build command saw */
    $this->build = function (bool $tcp, array $buildEnv = [], ?string $code = null): array {
        $config = new SnapshotConfig(
            connection: 'mysql',
            database: 'app_test',
            hashPaths: [],
            buildCommand: [PHP_BINARY, '-r', $code ?? 'file_put_contents('.var_export($this->out, true).', json_encode(getenv()));'],
            buildEnv: $buildEnv,
            snapshotDir: $this->tmp.'/snapshots',
            runtimeDir: $this->tmp.'/run',
            appBasePath: $this->tmp,
            mysqldBinary: null,
            maxServers: 0,
            slotsDir: $this->tmp.'/slots',
            tcp: $tcp,
        );
        $tcp
            ? SnapshotBuildRunner::run($config, '', 'app_test', 33099)
            : SnapshotBuildRunner::run($config, '/tmp/x.sock', 'app_test');

        return json_decode((string) file_get_contents($this->out), true);
    };
});

afterEach(function () {
    foreach (array_keys($this->parentEnv ?? []) as $name) {
        putenv($name);
    }
    if (isset($this->tmp)) {
        Dirs::delete($this->tmp);
    }
});

it('points the build at the loopback port and empties what would lead elsewhere', function () {
    // Empty, not missing: a missing variable would let the app's .env fill it in.
    expect(($this->build)(true))->toMatchArray([
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '33099',
        'DB_SOCKET' => '',
        'DB_URL' => '',
        'DATABASE_URL' => '',
        'DB_DATABASE' => 'app_test',
        'DB_USERNAME' => 'root',
        'DB_PASSWORD' => '',
    ]);
});

it('lets build_env win in TCP mode too', function () {
    expect(($this->build)(true, ['DB_HOST' => 'localhost', 'APP_ENV' => 'testing']))
        ->toMatchArray(['DB_HOST' => 'localhost', 'APP_ENV' => 'testing', 'DB_PORT' => '33099']);
});

it('writes the build log under the runtime dir in TCP mode', function () {
    ($this->build)(true);

    expect(glob($this->tmp.'/run/*.log'))->toBe([$this->tmp.'/run/warp-build-'.getmypid().'.log']);
});

it('reports the build output from that log when the command fails', function () {
    ($this->build)(true, [], 'echo "no such table"; exit(3);');
})->throws(RuntimeException::class, "[warp] snapshot build command exited 3:\nno such table");

it('leaves the socket-mode environment as it was', function () {
    expect(($this->build)(false))
        ->toMatchArray(['DB_SOCKET' => '/tmp/x.sock', ...$this->parentEnv])
        ->and(is_dir($this->tmp.'/run'))->toBeFalse();
});
