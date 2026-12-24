<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use Closure;
use RawPHP\Warp\Support\Dirs;
use RuntimeException;

/**
 * Throwaway mysqld process control, on a private Unix socket (the constructor)
 * or, where those are closed, on a loopback TCP port of its own ({@see tcp()}).
 *
 * @internal Not a host-facing API.
 */
final class MysqldServer
{
    /** Ports tried before a TCP start gives up: each loss is a rare race, so ten in a row is not one. */
    private const PORT_ATTEMPTS = 10;

    /** @var resource|null */
    private $process = null;

    private ?int $port = null;

    /** Size of the error log when the current mysqld was spawned; it is appended to across starts. */
    private int $logOffset = 0;

    /**
     * @param  string|null  $tmpdir  set only in TCP mode, by {@see tcp()}
     * @param  (Closure(): int)|null  $pickPort
     */
    public function __construct(
        private readonly MysqlBinaries $binaries,
        private readonly string $datadir,
        private readonly string $socket,
        private readonly string $errorLog,
        private readonly ?string $tmpdir = null,
        private readonly ?Closure $pickPort = null,
    ) {
        // macOS caps sun_path at 104 bytes; fail loudly here, not deep inside mysqld.
        if (strlen($this->socket) > 100) {
            throw new RuntimeException(
                '[warp] socket path too long ('.strlen($this->socket).' > 100 chars): '.$this->socket,
            );
        }
    }

    /**
     * A server on 127.0.0.1 with no Unix socket. mysqld gets $tmpdir because it
     * stats its temp directory at start, and aborts when TMPDIR (or /tmp) is closed.
     *
     * @param  (Closure(): int)|null  $pickPort  test seam; null picks a free port
     */
    public static function tcp(
        MysqlBinaries $binaries,
        string $datadir,
        string $tmpdir,
        string $errorLog,
        ?Closure $pickPort = null,
    ): self {
        return new self($binaries, $datadir, '', $errorLog, $tmpdir, $pickPort ?? self::freePort(...));
    }

    /** Path of the Unix socket; empty in TCP mode. */
    public function socket(): string
    {
        return $this->socket;
    }

    /** Port on 127.0.0.1, chosen by {@see start()}; null in socket mode. */
    public function port(): ?int
    {
        return $this->port;
    }

    /** Create a virgin datadir with root@localhost and no password. */
    public function initialize(int $timeoutSeconds = 120): void
    {
        Dirs::ensure(dirname($this->datadir));

        if ($this->tmpdir !== null) {
            Dirs::ensure($this->tmpdir);
        }

        self::runToCompletion($this->initializeFlags(), $timeoutSeconds, $this->errorLog);
    }

    public function start(int $timeoutSeconds = 60): void
    {
        if ($this->tmpdir === null) {
            $this->spawn();
            $this->waitUntilReady($timeoutSeconds);

            return;
        }

        Dirs::ensure($this->tmpdir);

        // Nothing can reserve a port for mysqld, so another process may take the
        // picked one before mysqld binds it. mysqld then exits and says so.
        for ($attempt = 1; ; $attempt++) {
            $this->port = ($this->pickPort)();
            clearstatcache(true, $this->errorLog);
            $this->logOffset = (int) @filesize($this->errorLog);
            $this->spawn();

            try {
                $this->waitUntilReady($timeoutSeconds);

                return;
            } catch (RuntimeException $e) {
                if ($attempt === self::PORT_ATTEMPTS || ! str_contains($this->logSinceSpawn(), 'Bind on TCP/IP port')) {
                    throw $e;
                }
            }
        }
    }

    private function spawn(): void
    {
        $this->process = proc_open($this->flags(), [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $this->errorLog, 'a'],
            2 => ['file', $this->errorLog, 'a'],
        ], $pipes);

        if ($this->process === false) {
            throw new RuntimeException('[warp] failed to spawn mysqld');
        }
    }

    public function running(): bool
    {
        return is_resource($this->process) && proc_get_status($this->process)['running'];
    }

    public function createDatabase(string $name): void
    {
        self::runToCompletion([
            $this->binaries->mysqladmin,
            '--no-defaults',
            ...($this->tmpdir === null
                ? ['--socket='.$this->socket]
                : ['--protocol=TCP', '--host=127.0.0.1', '--port='.$this->port]),
            '--user=root',
            'create',
            $name,
        ], 30, $this->errorLog);
    }

    /** SIGTERM = clean InnoDB shutdown; golden clones must never need crash recovery. */
    public function stop(int $timeoutSeconds = 60): void
    {
        if (! is_resource($this->process)) {
            return;
        }

        proc_terminate($this->process, 15);

        $deadline = microtime(true) + $timeoutSeconds;

        while (proc_get_status($this->process)['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($this->process, 9);
                proc_close($this->process);
                $this->process = null;

                throw new RuntimeException('[warp] mysqld refused to shut down cleanly — see '.$this->errorLog);
            }

            usleep(50_000);
        }

        proc_close($this->process);
        $this->process = null;
    }

    /** @return list<string> */
    private function initializeFlags(): array
    {
        return [
            $this->binaries->mysqld,
            '--no-defaults',
            '--initialize-insecure',
            '--datadir='.$this->datadir,
            '--log-error='.$this->errorLog,
            '--innodb-use-native-aio=OFF',          // initialize starts InnoDB too: same AIO context grab as a worker start
            ...($this->tmpdir === null ? [] : ['--tmpdir='.$this->tmpdir]),
        ];
    }

    /** @return list<string> */
    private function flags(): array
    {
        return [
            $this->binaries->mysqld,
            '--no-defaults',
            '--datadir='.$this->datadir,
            '--socket='.$this->socket,
            '--pid-file='.$this->datadir.'/warp-mysqld.pid',
            '--log-error='.$this->errorLog,
            ...($this->tmpdir === null
                ? ['--skip-networking']             // unix socket only — no port juggling
                : ['--bind-address=127.0.0.1', '--port='.$this->port, '--tmpdir='.$this->tmpdir]),
            '--mysqlx=OFF',                         // no second (X plugin) socket
            '--skip-log-bin',                       // throwaway data: durability off
            '--sync_binlog=0',
            '--innodb_flush_log_at_trx_commit=0',
            '--innodb_doublewrite=OFF',
            '--innodb-use-native-aio=OFF',          // native AIO draws on host-wide fs.aio-max-nr; many parallel mysqlds exhaust it and fail with io_setup() EAGAIN
            '--max_connections=1000',               // ephemeral per-worker mysqld: the stock 151 default is production-tuned and a warm worker exhausts it
            '--table_open_cache=200',               // each cached open table holds its own parsed triggers; the 4000 default lets trigger-heavy schemas grow to GBs
            '--table_definition_cache=400',         // bound cached table definitions alongside the open-table cache
            // performance_schema stays on: host tests read it (for example performance_schema.data_locks to assert row locks)
            '--performance_schema_events_statements_history_long_size=0',   // performance_schema's own memory: the *_history_long
            '--performance_schema_events_stages_history_long_size=0',       // consumers are off by default, yet their buffers are
            '--performance_schema_events_waits_history_long_size=0',        // allocated up front (tens of MB per worker)
            '--performance_schema_events_transactions_history_long_size=0', // so those four tables stay empty even if a host enables their consumers
            '--performance_schema_digests_size=1000',                       // digest summary rows: 1000 fits a test suite, the autosized 10000 costs ~50 MB
            '--innodb_buffer_pool_size=32M',        // test datasets are tiny; the 128M default is per worker, times every parallel worker
            '--innodb_log_buffer_size=8M',          // the 64M default is sized for big production transactions
            '--temptable_max_ram=64M',              // cap in-memory temp tables (1G default); larger ones spill to disk
        ];
    }

    private function waitUntilReady(int $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            if (! $this->running()) {
                $this->process = null;

                throw new RuntimeException('[warp] mysqld exited during startup — see '.$this->errorLog);
            }

            if ($this->acceptsConnections()) {
                return;
            }

            usleep(50_000);
        }

        $this->stop();

        throw new RuntimeException('[warp] mysqld not ready within '.$timeoutSeconds.'s — see '.$this->errorLog);
    }

    private function acceptsConnections(): bool
    {
        // On TCP an answer proves nothing by itself: until our mysqld finds the port
        // taken, the one answering is whoever took it. Only our own log can tell.
        if ($this->tmpdir !== null
            && preg_match('/ready for connections\b.*\bport: '.$this->port.'\b/', $this->logSinceSpawn()) !== 1) {
            return false;
        }

        // mysqld creates the socket only once it accepts connections.
        $address = $this->tmpdir === null ? 'unix://'.$this->socket : 'tcp://127.0.0.1:'.$this->port;
        $probe = @stream_socket_client($address, $errno, $error, 1);

        if ($probe === false) {
            return false;
        }

        fclose($probe);

        return true;
    }

    private function logSinceSpawn(): string
    {
        return (string) @file_get_contents($this->errorLog, offset: $this->logOffset);
    }

    /** A port free right now: the kernel picks one for a listener we close again. */
    private static function freePort(): int
    {
        $listener = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

        if ($listener === false) {
            throw new RuntimeException('[warp] cannot open a TCP port on 127.0.0.1: '.$error);
        }

        $name = (string) stream_socket_get_name($listener, false);
        fclose($listener);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /** @param list<string> $command */
    private static function runToCompletion(array $command, int $timeoutSeconds, string $errorLog): void
    {
        $process = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $errorLog, 'a'],
            2 => ['file', $errorLog, 'a'],
        ], $pipes);

        if ($process === false) {
            throw new RuntimeException('[warp] failed to run '.$command[0]);
        }

        $deadline = microtime(true) + $timeoutSeconds;

        while (proc_get_status($process)['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                proc_close($process);

                throw new RuntimeException('[warp] timed out: '.implode(' ', $command).' — see '.$errorLog);
            }

            usleep(50_000);
        }

        $exit = proc_get_status($process)['exitcode'];
        proc_close($process);

        if ($exit !== 0) {
            throw new RuntimeException('[warp] `'.implode(' ', $command).'` exited '.$exit.' — see '.$errorLog);
        }
    }
}
