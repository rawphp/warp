<?php

declare(strict_types=1);

use RawPHP\Warp\Db\MysqlBinaries;
use RawPHP\Warp\Db\MysqldServer;
use RawPHP\Warp\Support\Dirs;

/** TCP mode against a real mysqld: runs where Unix sockets are refused, and where they are not. */
beforeEach(function () {
    if (! mysqldAvailable()) {
        $this->markTestSkipped('mysqld not found — install MySQL 8 or set WARP_DB_MYSQLD');
    }
    if (! extension_loaded('pdo_mysql')) {
        $this->markTestSkipped('pdo_mysql not loaded');
    }

    $this->tmp = sys_get_temp_dir().'/warp-srv-tcp-'.bin2hex(random_bytes(4));
    $this->makeServer = fn (?Closure $pickPort = null): MysqldServer => $this->server = MysqldServer::tcp(
        MysqlBinaries::discover(),
        $this->tmp.'/datadir',
        $this->tmp.'/tmp',
        $this->tmp.'/error.log',
        $pickPort,
    );
    $this->connect = fn (string $database = ''): PDO => new PDO(
        'mysql:host=127.0.0.1;port='.$this->server->port().';dbname='.$database,
        'root',
        '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
});

afterEach(function () {
    try {
        if (isset($this->server)) {
            $this->server->stop();
        }
    } finally {
        if (isset($this->tmp)) {
            Dirs::delete($this->tmp);
        }
    }
});

it('initializes, serves a database on loopback with no Unix socket, and restarts cleanly', function () {
    ($this->makeServer)();
    $this->server->initialize();
    $this->server->start();
    $this->server->createDatabase('warp_it');

    $vars = ($this->connect)('warp_it')->query(
        'SELECT @@port AS port, @@bind_address AS bind_address, @@socket AS socket, @@tmpdir AS tmpdir,'
        .' @@skip_networking AS skip_networking, @@datadir AS datadir, DATABASE() AS db',
    )->fetch(PDO::FETCH_ASSOC);

    expect((int) $vars['port'])->toBe($this->server->port())
        ->and($vars['bind_address'])->toBe('127.0.0.1')
        ->and($vars['socket'])->toBe('')
        ->and($vars['tmpdir'])->toBe($this->tmp.'/tmp')
        ->and((int) $vars['skip_networking'])->toBe(0)
        ->and(rtrim($vars['datadir'], '/'))->toBe($this->tmp.'/datadir')
        ->and($vars['db'])->toBe('warp_it');

    $sockets = array_filter(
        iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tmp, FilesystemIterator::SKIP_DOTS)), false),
        static fn (SplFileInfo $file): bool => @filetype($file->getPathname()) === 'socket',
    );
    expect($sockets)->toBe([]);

    $this->server->stop();
    $this->server->start();

    expect($this->server->running())->toBeTrue()
        ->and((string) file_get_contents($this->tmp.'/error.log'))->not->toContain('Database was not shut down normally');
});

it('moves to another port, on the same datadir, when a real mysqld finds the first one taken', function () {
    $holder = stream_socket_server('tcp://127.0.0.1:0');
    $taken = (int) substr(strrchr(stream_socket_get_name($holder, false), ':'), 1);
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $free = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $ports = [$taken, $free];

    try {
        ($this->makeServer)(static function () use (&$ports): int {
            return array_shift($ports);
        });
        $this->server->initialize();
        $this->server->start();

        expect($this->server->port())->toBe($free)
            ->and((int) ($this->connect)()->query('SELECT @@port')->fetchColumn())->toBe($free);
    } finally {
        fclose($holder);
    }
});
