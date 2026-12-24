<?php

declare(strict_types=1);

use RawPHP\Warp\Db\MysqlBinaries;
use RawPHP\Warp\Db\MysqldServer;
use RawPHP\Warp\Db\UnstoppableMysqld;
use RawPHP\Warp\Support\Dirs;
use RawPHP\Warp\Tests\Fixtures\FakeMysqld;

beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/warp-tcp-'.bin2hex(random_bytes(4));
    Dirs::ensure($this->tmp.'/datadir');
    $this->log = $this->tmp.'/error.log';
    $this->holders = [];

    $this->fakeMysqld = fn (float $sleep = 0.0): MysqlBinaries => FakeMysqld::write($this->tmp, $sleep);

    /** @param list<int>|null $ports handed out in order; null = the server's own pick */
    $this->tcpServer = function (MysqlBinaries $binaries, ?array $ports = null): MysqldServer {
        $pick = $ports === null ? null : function () use (&$ports): int {
            $this->picked[] = $ports[0];

            return count($ports) > 1 ? array_shift($ports) : $ports[0];
        };
        $this->picked = [];

        return $this->server = MysqldServer::tcp($binaries, $this->tmp.'/datadir', $this->tmp.'/tmp', $this->log, $pick);
    };

    /** Bind a port and keep it, as a stranger's server would. */
    $this->takenPort = function (): int {
        $this->holders[] = $holder = stream_socket_server('tcp://127.0.0.1:0');

        return (int) substr(strrchr(stream_socket_get_name($holder, false), ':'), 1);
    };
    $this->freePort = function (): int {
        $port = ($this->takenPort)();
        fclose(array_pop($this->holders));

        return $port;
    };
});

afterEach(function () {
    if (isset($this->server)) {
        $this->server->stop();
    }
    foreach ($this->holders ?? [] as $holder) {
        fclose($holder);
    }
    if (isset($this->tmp)) {
        Dirs::delete($this->tmp);
    }
});

it('starts mysqld on loopback TCP, with no Unix socket and its own tmpdir', function () {
    $server = ($this->tcpServer)(($this->fakeMysqld)());
    $server->start();

    $flags = (fn () => $this->flags())->call($server);

    expect($flags)
        ->toContain('--socket=')
        ->toContain('--bind-address=127.0.0.1')
        ->toContain('--port='.$server->port())
        ->toContain('--tmpdir='.$this->tmp.'/tmp')
        ->toContain('--mysqlx=OFF')
        ->not->toContain('--skip-networking')
        ->and(is_dir($this->tmp.'/tmp'))->toBeTrue()
        ->and($server->socket())->toBe('')
        ->and($server->port())->toBeGreaterThan(0);
});

it('initializes the datadir with the same tmpdir, which mysqld stats at once', function () {
    $flags = (fn () => $this->initializeFlags())->call(($this->tcpServer)(($this->fakeMysqld)()));

    expect($flags)->toContain('--initialize-insecure')->toContain('--tmpdir='.$this->tmp.'/tmp');
});

it('changes no flag in socket mode', function () {
    $server = new MysqldServer(new MysqlBinaries('/m', '/a'), '/d', '/s.sock', '/e.log');
    $flags = (fn () => $this->flags())->call($server);
    $initialize = (fn () => $this->initializeFlags())->call($server);

    expect(array_slice($flags, 0, 8))->toBe([
        '/m', '--no-defaults', '--datadir=/d', '--socket=/s.sock', '--pid-file=/d/warp-mysqld.pid',
        '--log-error=/e.log', '--skip-networking', '--mysqlx=OFF',
    ])
        ->and(implode(' ', [...$flags, ...$initialize]))->not->toMatch('/--(port|bind-address|tmpdir)/')
        ->and($server->port())->toBeNull();
});

it('tries another port when the picked one was taken before mysqld bound it', function () {
    $taken = ($this->takenPort)();
    $free = ($this->freePort)();
    $server = ($this->tcpServer)(($this->fakeMysqld)(), [$taken, $free]);

    $server->start();

    expect($this->picked)->toBe([$taken, $free])
        ->and($server->port())->toBe($free)
        ->and($server->running())->toBeTrue();
});

it('is not ready while another server answers on the port it is about to lose', function () {
    // The stranger accepts connections all along; our mysqld takes a moment to find that out.
    $taken = ($this->takenPort)();
    $free = ($this->freePort)();
    $server = ($this->tcpServer)(($this->fakeMysqld)(0.4), [$taken, $free]);

    $server->start();

    expect($server->port())->toBe($free);
});

it('does not take an earlier start\'s log lines for this one\'s', function () {
    $taken = ($this->takenPort)();
    $free = ($this->freePort)();
    // The log outlives a recycle: an earlier mysqld was ready on this very port.
    file_put_contents($this->log, "mysqld: ready for connections. Version: '8.4.0'  socket: ''  port: {$taken}  MySQL.\n");
    $server = ($this->tcpServer)(($this->fakeMysqld)(0.4), [$taken, $free]);

    $server->start();

    expect($server->port())->toBe($free);
});

it('gives up after ten taken ports', function () {
    $server = ($this->tcpServer)(($this->fakeMysqld)(), [($this->takenPort)()]);

    expect(fn () => $server->start())->toThrow(RuntimeException::class, '[warp] mysqld exited during startup')
        ->and($this->picked)->toHaveCount(10);
});

it('does not retry a mysqld that died of something else, even after an earlier taken port', function () {
    file_put_contents($this->log, "Can't start server: Bind on TCP/IP port: Address already in use\n");
    file_put_contents($this->tmp.'/broken', "#!/bin/sh\nexit 1\n");
    chmod($this->tmp.'/broken', 0755);
    $server = ($this->tcpServer)(new MysqlBinaries($this->tmp.'/broken', '/a'), [($this->freePort)()]);

    expect(fn () => $server->start())->toThrow(RuntimeException::class, '[warp] mysqld exited during startup')
        ->and($this->picked)->toHaveCount(1);
});

it('creates the database over TCP', function () {
    // mysqladmin records its arguments.
    file_put_contents($this->tmp.'/mysqladmin', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > '{$this->tmp}/args'\n");
    chmod($this->tmp.'/mysqladmin', 0755);
    $server = ($this->tcpServer)(new MysqlBinaries(($this->fakeMysqld)()->mysqld, $this->tmp.'/mysqladmin'));

    $server->start();
    $server->createDatabase('app_test');

    expect(file($this->tmp.'/args', FILE_IGNORE_NEW_LINES))->toBe([
        '--no-defaults', '--protocol=TCP', '--host=127.0.0.1', '--port='.$server->port(), '--user=root', 'create', 'app_test',
    ]);
});

describe('a mysqld that may not be signalled', function () {
    // AppArmor confines /usr/sbin/mysqld: from inside a sandbox every signal is refused.
    beforeEach(function () {
        $this->signals = [];
        $this->delivered = [];
        $this->unkillable = [];
        MysqldServer::installTestSignal(function ($process, int $signal): bool {
            $this->unkillable[(int) $process] = $process;
            if (in_array($signal, $this->delivered, true)) {
                return true;
            }
            $this->signals[] = $signal;

            return false;
        });
        $this->stuck = function (): MysqldServer {
            file_put_contents($this->tmp.'/stuck', "#!/bin/sh\nexec sleep 949\n");
            chmod($this->tmp.'/stuck', 0755);

            return MysqldServer::tcp(new MysqlBinaries($this->tmp.'/stuck', '/a'), $this->tmp.'/datadir', $this->tmp.'/tmp', $this->log);
        };
    });

    afterEach(function () {
        MysqldServer::installTestSignal(null);
        foreach ($this->unkillable as $process) {
            proc_terminate($process, 9);
            proc_close($process);
        }
    });

    it('is found out while it starts, not when it is time to stop it', function (Closure $use) {
        $server = ($this->stuck)();
        $started = microtime(true);

        expect(fn () => $use($server))->toThrow(function (UnstoppableMysqld $e) {
            expect($e->getMessage())
                ->toMatch('~^\[warp\] cannot stop \S*(mysqld|stuck) \(pid '.proc_get_status(end($this->unkillable))['pid'].'\)~')
                ->toContain('WARP_DB_MYSQLD');
        })
            ->and(microtime(true) - $started)->toBeLessThan(5.0)
            // Harmless: a mysqld that does take signals gets this one too.
            ->and($this->signals)->toBe([28])
            ->and($server->running())->toBeFalse();
    })->with([
        'initialize' => [static fn (MysqldServer $server) => $server->initialize()],
        'start' => [static fn (MysqldServer $server) => $server->start()],
    ]);

    it('is not retried on another port', function () {
        file_put_contents($this->tmp.'/stuck', "#!/bin/sh\necho 'Bind on TCP/IP port: Address already in use'\necho up > {$this->tmp}/up\nexec sleep 949\n");
        chmod($this->tmp.'/stuck', 0755);
        $server = ($this->tcpServer)(new MysqlBinaries($this->tmp.'/stuck', '/a'), [($this->freePort)()]);
        MysqldServer::installTestSignal(function ($process): bool {
            $this->unkillable[(int) $process] = $process;

            return ! is_file($this->tmp.'/up');
        });

        expect(fn () => $server->start())->toThrow(UnstoppableMysqld::class)
            ->and($this->picked)->toHaveCount(1);
    });

    it('is named beside the failure it was to be stopped after', function () {
        $this->delivered = [28];
        $server = MysqldServer::tcp(($this->fakeMysqld)(), $this->tmp.'/datadir', $this->tmp.'/tmp', $this->log);
        $server->start();
        $failure = new LogicException('the migration failed');

        $thrown = $server->stopAfter($failure);

        expect($thrown)->toBeInstanceOf(UnstoppableMysqld::class)
            ->and($thrown->getMessage())->toStartWith("the migration failed\n[warp] cannot stop mysqld (pid ")->toContain('WARP_DB_MYSQLD')
            ->and($thrown->getPrevious())->toBe($failure);
    });

    it('does not hide that it was never ready', function () {
        $this->delivered = [28];

        expect(fn () => ($this->stuck)()->start(1))
            ->toThrow(UnstoppableMysqld::class, "[warp] mysqld not ready within 1s — see {$this->log}\n[warp] cannot stop mysqld (pid ");
    });

    it('is given up on at once, by pid and with the way out', function () {
        $this->delivered = [28]; // so that it starts
        $server = MysqldServer::tcp(($this->fakeMysqld)(), $this->tmp.'/datadir', $this->tmp.'/tmp', $this->log);
        $server->start();
        $started = microtime(true);
        $message = '';

        try {
            $server->stop();
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        $pid = proc_get_status(end($this->unkillable))['pid'];

        expect($message)->toContain('[warp] cannot stop mysqld (pid '.$pid.')')->toContain('WARP_DB_MYSQLD')
            ->and(microtime(true) - $started)->toBeLessThan(5.0)
            ->and($this->signals)->toBe([15, 9])
            ->and($server->running())->toBeFalse();

        $server->stop(); // nothing left to do, and nothing to wait for
        expect($this->signals)->toBe([15, 9]);
    });

    it('does not hold up a command that ran out of time', function () {
        $this->delivered = [28];
        $server = ($this->stuck)();
        $started = microtime(true);

        expect(fn () => $server->initialize(1))->toThrow(RuntimeException::class, 'WARP_DB_MYSQLD')
            ->and(microtime(true) - $started)->toBeLessThan(6.0)
            ->and($this->signals)->toBe([9]);
    });
});

it('hands back the failure alone when mysqld could be stopped after it', function () {
    $server = ($this->tcpServer)(($this->fakeMysqld)());
    $server->start();
    $failure = new LogicException('the migration failed');

    expect($server->stopAfter($failure))->toBe($failure)
        ->and($server->running())->toBeFalse();
});

it('kills a mysqld that ignores SIGTERM and says it did not shut down cleanly', function () {
    file_put_contents($this->tmp.'/deaf', "#!/bin/sh\ntrap '' TERM\necho up > {$this->tmp}/up\nwhile :; do sleep 0.1; done\n");
    chmod($this->tmp.'/deaf', 0755);
    $server = ($this->tcpServer)(new MysqlBinaries($this->tmp.'/deaf', '/a'));
    (fn () => $this->spawn())->call($server);
    while (! is_file($this->tmp.'/up')) {
        usleep(10_000);
    }

    expect(fn () => $server->stop(1))->toThrow(RuntimeException::class, '[warp] mysqld refused to shut down cleanly')
        ->and($server->running())->toBeFalse();
});
