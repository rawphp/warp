<?php

declare(strict_types=1);

use RawPHP\Warp\Db\SnapshotBuildRunner;
use RawPHP\Warp\Db\SnapshotConfig;
use RawPHP\Warp\Support\Dirs;
use RawPHP\Warp\Tests\Fixtures\BuildApp;

beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/warp-build-tcp-'.bin2hex(random_bytes(4));
    BuildApp::write($this->tmp);
    $this->out = $this->tmp.'/env.json';

    // What the developer's shell says; the build must not follow it to a real server.
    $this->parentEnv = ['DB_HOST' => 'real.example', 'DB_PORT' => '3306', 'DB_URL' => 'mysql://real.example/app'];
    foreach ($this->parentEnv as $name => $value) {
        putenv($name.'='.$value);
    }

    /** @return array<string, string> the environment the build command saw */
    $this->build = function (bool $tcp, array $buildEnv = [], ?string $code = null, array $arguments = []): array {
        $config = new SnapshotConfig(
            connection: 'mysql',
            database: 'app_test',
            hashPaths: [],
            buildCommand: [PHP_BINARY, '-r', $code ?? 'file_put_contents('.var_export($this->out, true).', json_encode(getenv()));', '--', ...$arguments],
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
    expect(($this->build)(true, ['DB_USERNAME' => 'builder', 'APP_ENV' => 'testing']))
        ->toMatchArray(['DB_USERNAME' => 'builder', 'APP_ENV' => 'testing', 'DB_PORT' => '33099']);
});

// The build runs `migrate --force`. Each of these apps would run it on a server that is not Warp's.
it('refuses to build when the app\'s own config leads to another server', function (string $connection, string $env, string $target) {
    BuildApp::write($this->tmp, BuildApp::WIRED."\n".$connection, $env);

    expect(fn () => ($this->build)(true))->toThrow(function (RuntimeException $e) use ($target) {
        expect($e->getMessage())
            ->toStartWith('[warp] the snapshot build would not run on Warp\'s own mysqld (127.0.0.1:33099)')
            ->toContain($target)
            ->toContain('Nothing was migrated')
            ->toContain('warp.db.build_env')
            ->not->toContain('s3cret');
    })
        ->and(is_file($this->out))->toBeFalse();
})->with([
    'a write host from .env' => [
        "'read' => ['host' => env('DB_HOST')], 'write' => ['host' => env('DB_WRITE_HOST')],",
        'DB_WRITE_HOST=primary.example', "'mysql' (write) goes to primary.example:33099",
    ],
    'a read host in a list' => [
        "'read' => [['host' => '127.0.0.1'], ['host' => ['127.0.0.1', 'replica.example']]], 'write' => ['host' => '127.0.0.1'],",
        '', "'mysql' (read) goes to replica.example:33099",
    ],
    'a direct host' => [
        "'direct' => ['host' => 'direct.example'],",
        '', "'mysql' (direct) goes to direct.example:33099",
    ],
    'a url from a variable of the app\'s own' => [
        "'url' => env('MYSQL_URL'),",
        'MYSQL_URL=mysql://admin:s3cret@url.example:3307/production', "'mysql' goes to url.example:3307",
    ],
    'a hard-coded host' => ["'host' => 'hard.example',", '', "'mysql' goes to hard.example:33099"],
    'a hard-coded port' => ["'port' => 3306,", '', "'mysql' goes to 127.0.0.1:3306"],
    'no port, which means 3306' => ["'port' => null,", '', "'mysql' goes to 127.0.0.1:3306"],
    'localhost, which means a socket' => ["'host' => 'localhost',", '', "'mysql' goes to localhost:33099"],
    'a hard-coded socket' => ["'unix_socket' => '/run/mysqld/mysqld.sock',", '', "'mysql' goes to /run/mysqld/mysqld.sock"],
]);

it('refuses to build when the default connection is another one, on another server', function () {
    BuildApp::write($this->tmp, default: "'elsewhere'");

    expect(fn () => ($this->build)(true))->toThrow(RuntimeException::class, "'elsewhere' goes to default.example:3306")
        ->and(is_file($this->out))->toBeFalse();
});

it('refuses to build when the default connection is a sqlite file, unless --database picks Warp\'s', function () {
    // `migrate --force` would run on the developer's own file.
    BuildApp::write($this->tmp, default: "'sqlite'");

    expect(fn () => ($this->build)(true))->toThrow(function (RuntimeException $e) {
        // The app sees its own path resolved, with no symlink in it.
        expect($e->getMessage())->toMatch("~'sqlite' goes to /\\S*/".basename($this->tmp).'/database/real\.sqlite\.~');
    })
        ->and(is_file($this->out))->toBeFalse()
        ->and(($this->build)(true, [], null, ['--database=mysql']))->toHaveKey('DB_PORT', '33099');
});

it('refuses to build when Warp\'s connection is a sqlite file in the build\'s process', function () {
    BuildApp::write($this->tmp, "'driver' => 'sqlite', 'database' => null,");

    expect(fn () => ($this->build)(true))->toThrow(RuntimeException::class, "'mysql' goes to (no file)")
        ->and(is_file($this->out))->toBeFalse();
});

it('follows --database and --env on the build command, as artisan does', function () {
    file_put_contents($this->tmp.'/.env.other', "MYSQL_URL=mysql://env.example/app\n");
    BuildApp::write($this->tmp, BuildApp::WIRED."\n'url' => env('MYSQL_URL'),");

    expect(($this->build)(true))->toHaveKey('DB_PORT', '33099')
        ->and(fn () => ($this->build)(true, [], null, ['--env=other']))->toThrow(RuntimeException::class, "'mysql' goes to env.example:33099")
        ->and(fn () => ($this->build)(true, [], null, ['--database=elsewhere']))->toThrow(RuntimeException::class, "'elsewhere' goes to default.example:3306")
        ->and(fn () => ($this->build)(true, [], null, ['--database', 'elsewhere']))->toThrow(RuntimeException::class, "'elsewhere' goes to default.example:3306");
});

it('refuses to build on a cached config, which no environment variable reaches', function () {
    exec(sprintf('cd %s && DB_CONNECTION=mysql DB_HOST=cached.example DB_URL= %s artisan config:cache 2>&1', escapeshellarg($this->tmp), escapeshellarg(PHP_BINARY)), $output, $exit);
    expect($exit)->toBe(0, implode("\n", $output));

    expect(fn () => ($this->build)(true))->toThrow(RuntimeException::class, "'mysql' goes to cached.example:3306")
        ->and(is_file($this->out))->toBeFalse();
});

it('refuses to build when it cannot tell where the build would go', function (string $bootstrap, string $reason) {
    file_put_contents($this->tmp.'/bootstrap/app.php', $bootstrap);

    expect(fn () => ($this->build)(true))->toThrow(RuntimeException::class, $reason)
        ->and(is_file($this->out))->toBeFalse();
})->with([
    'an app that fails to boot' => ['<?php throw new LogicException("boot failed");', 'boot failed'],
    'an app that stops the process' => ['<?php exit(0);', 'cannot tell which server the snapshot build would use'],
]);

it('refuses to build in a directory that is no Laravel app', function () {
    Dirs::delete($this->tmp.'/bootstrap');

    expect(fn () => ($this->build)(true))->toThrow(RuntimeException::class, 'bootstrap/app.php')
        ->and(is_file($this->out))->toBeFalse();
});

it('builds when every host and port ends at Warp\'s mysqld', function (string $connection, string $env, array $buildEnv) {
    BuildApp::write($this->tmp, BuildApp::WIRED."\n".$connection, $env);

    expect(($this->build)(true, $buildEnv))->toHaveKey('DB_PORT', '33099');
})->with([
    'a DB_URL in .env' => ['', 'DB_URL=mysql://real.example/app', []],
    'read and write hosts from DB_HOST' => ["'read' => ['host' => [env('DB_HOST')]], 'write' => ['host' => env('DB_HOST')],", '', []],
    'a url emptied by build_env' => ["'url' => env('MYSQL_URL'),", 'MYSQL_URL=mysql://real.example/app', ['MYSQL_URL' => '']],
    'a write host set by build_env' => [
        "'read' => ['host' => env('DB_HOST')], 'write' => ['host' => env('DB_WRITE_HOST')],",
        'DB_WRITE_HOST=primary.example', ['DB_WRITE_HOST' => '127.0.0.1'],
    ],
]);

it('writes the build log under the runtime dir in TCP mode', function () {
    ($this->build)(true);

    expect(glob($this->tmp.'/run/*.log'))->toBe([$this->tmp.'/run/warp-build-'.getmypid().'.log']);
});

it('reports the build output from that log when the command fails', function () {
    ($this->build)(true, [], 'echo "no such table"; exit(3);');
})->throws(RuntimeException::class, "[warp] snapshot build command exited 3:\nno such table");

it('leaves the socket-mode environment as it was, and checks nothing there', function () {
    BuildApp::write($this->tmp, "'driver' => 'mysql', 'host' => 'hard.example',");

    expect(($this->build)(false))
        ->toMatchArray(['DB_SOCKET' => '/tmp/x.sock', ...$this->parentEnv])
        ->and(is_dir($this->tmp.'/run'))->toBeFalse();
});
