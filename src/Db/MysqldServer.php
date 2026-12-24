<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use Closure;
use RawPHP\Warp\Support\Dirs;
use RuntimeException;
use Throwable;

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

    /** How long a process gets to disappear after a SIGKILL that was delivered. */
    private const KILL_SETTLE_SECONDS = 10;

    /**
     * SIGWINCH, ignored by a process that does not ask for it. Signal 0 would not
     * do: AppArmor lets it through to a process it refuses every real signal to.
     */
    private const HARMLESS_SIGNAL = 28;

    /** @var resource|null */
    private $process = null;

    private ?int $port = null;

    /** Size of the error log when the current mysqld was spawned; it is appended to across starts. */
    private int $logOffset = 0;

    /** @var (Closure(resource, int): bool)|null */
    private static ?Closure $testSignal = null;

    /**
     * @param  string|null  $tmpdir  mysqld's --tmpdir; null leaves it to mysqld
     * @param  bool  $tcp  set only by {@see tcp()}
     * @param  (Closure(): int)|null  $pickPort  needed when $tcp
     */
    public function __construct(
        private readonly MysqlBinaries $binaries,
        private readonly string $datadir,
        private readonly string $socket,
        private readonly string $errorLog,
        private readonly ?string $tmpdir = null,
        private readonly bool $tcp = false,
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
        return new self($binaries, $datadir, '', $errorLog, $tmpdir, true, $pickPort ?? self::freePort(...));
    }

    /**
     * @internal Install a test-only stand-in for sending signals. Not part of the public package API.
     *
     * @param  (Closure(resource, int): bool)|null  $signal  returns whether the signal was delivered
     */
    public static function installTestSignal(?Closure $signal): void
    {
        self::$testSignal = $signal;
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

        $this->ensureTmpdir();

        $this->runToCompletion($this->initializeFlags(), $timeoutSeconds);
    }

    public function start(int $timeoutSeconds = 60): void
    {
        $this->ensureTmpdir();

        if (! $this->tcp) {
            $this->spawn();
            $this->waitUntilReady($timeoutSeconds);

            return;
        }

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
                if ($e instanceof UnstoppableMysqld || $attempt === self::PORT_ATTEMPTS || ! str_contains($this->logSinceSpawn(), 'Bind on TCP/IP port')) {
                    throw $e;
                }
            }
        }
    }

    private function ensureTmpdir(): void
    {
        if ($this->tmpdir !== null) {
            Dirs::ensure($this->tmpdir);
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
        $this->runToCompletion([
            $this->binaries->mysqladmin,
            '--no-defaults',
            ...($this->tcp
                ? ['--protocol=TCP', '--host=127.0.0.1', '--port='.$this->port]
                : ['--socket='.$this->socket]),
            '--user=root',
            'create',
            $name,
        ], 30);
    }

    /** SIGTERM = clean InnoDB shutdown; golden clones must never need crash recovery. */
    public function stop(int $timeoutSeconds = 60): void
    {
        if (! is_resource($this->process)) {
            return;
        }

        $process = $this->process;
        $this->process = null;

        // A refused signal will not be obeyed later: only a delivered one is worth waiting for.
        $sent = self::signal($process, 15);

        if (self::exited($process, $sent ? $timeoutSeconds : 0)) {
            proc_close($process);

            return;
        }

        $this->kill($process, 'mysqld');

        throw new RuntimeException('[warp] mysqld refused to shut down cleanly — see '.$this->errorLog);
    }

    /**
     * Stop mysqld because of $failure, and return what to throw: $failure itself,
     * or, when mysqld could not be stopped, an exception that tells both.
     */
    public function stopAfter(Throwable $failure): Throwable
    {
        try {
            $this->stop();
        } catch (UnstoppableMysqld $e) {
            return $e->after($failure);
        } catch (Throwable) {
            // It is gone, only not cleanly: of no interest after a failure.
        }

        return $failure;
    }

    /**
     * SIGKILL, for a process that did not end by itself. Throws when it survives
     * that too: proc_close() would then wait for it for ever, so it is not called.
     *
     * @param  resource  $process
     */
    private function kill($process, string $name): void
    {
        $sent = self::signal($process, 9);

        if (! self::exited($process, $sent ? self::KILL_SETTLE_SECONDS : 0)) {
            throw UnstoppableMysqld::process($name, proc_get_status($process)['pid'], 'it is still running after SIGKILL');
        }

        proc_close($process);
    }

    /**
     * Find out while a process starts that it could not be stopped later. Ask on
     * every poll: AppArmor confines it from its exec on, not from the fork.
     *
     * @param  resource  $process
     */
    private static function mustTakeSignals($process, string $name): void
    {
        if (self::signal($process, self::HARMLESS_SIGNAL)) {
            return;
        }

        $status = proc_get_status($process);

        // One that has ended takes no signals either.
        if ($status['running']) {
            throw UnstoppableMysqld::process($name, $status['pid'], 'it refuses signals');
        }
    }

    /**
     * Whether the signal was delivered.
     *
     * @param  resource  $process
     */
    private static function signal($process, int $signal): bool
    {
        return self::$testSignal === null ? proc_terminate($process, $signal) : (self::$testSignal)($process, $signal);
    }

    /**
     * Wait up to $timeoutSeconds for $process to end; with 0, look once.
     *
     * @param  resource  $process
     * @param  string|null  $starting  its name, when it was only just started: see {@see mustTakeSignals()}
     */
    private static function exited($process, int $timeoutSeconds, ?string $starting = null): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (proc_get_status($process)['running']) {
            if (microtime(true) >= $deadline) {
                return false;
            }

            if ($starting !== null) {
                self::mustTakeSignals($process, $starting);
            }

            usleep(50_000);
        }

        return true;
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
            ...$this->tmpdirFlag(),
        ];
    }

    /** @return list<string> */
    private function tmpdirFlag(): array
    {
        return $this->tmpdir === null ? [] : ['--tmpdir='.$this->tmpdir];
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
            ...($this->tcp
                ? ['--bind-address=127.0.0.1', '--port='.$this->port]
                : ['--skip-networking']),           // unix socket only — no port juggling
            ...$this->tmpdirFlag(),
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

            try {
                self::mustTakeSignals($this->process, 'mysqld');
            } catch (UnstoppableMysqld $e) {
                $this->process = null; // nothing more can be done with it

                throw $e;
            }

            if ($this->acceptsConnections()) {
                return;
            }

            usleep(50_000);
        }

        throw $this->stopAfter(
            new RuntimeException('[warp] mysqld not ready within '.$timeoutSeconds.'s — see '.$this->errorLog),
        );
    }

    private function acceptsConnections(): bool
    {
        // On TCP an answer proves nothing by itself: until our mysqld finds the port
        // taken, the one answering is whoever took it. Only our own log can tell.
        if ($this->tcp
            && preg_match('/ready for connections\b.*\bport: '.$this->port.'\b/', $this->logSinceSpawn()) !== 1) {
            return false;
        }

        // mysqld creates the socket only once it accepts connections.
        $address = $this->tcp ? 'tcp://127.0.0.1:'.$this->port : 'unix://'.$this->socket;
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
    private function runToCompletion(array $command, int $timeoutSeconds): void
    {
        $process = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $this->errorLog, 'a'],
            2 => ['file', $this->errorLog, 'a'],
        ], $pipes);

        if ($process === false) {
            throw new RuntimeException('[warp] failed to run '.$command[0]);
        }

        if (! self::exited($process, $timeoutSeconds, $command[0])) {
            $this->kill($process, $command[0]);

            throw new RuntimeException('[warp] timed out: '.implode(' ', $command).' — see '.$this->errorLog);
        }

        $exit = proc_get_status($process)['exitcode'];
        proc_close($process);

        if ($exit !== 0) {
            throw new RuntimeException('[warp] `'.implode(' ', $command).'` exited '.$exit.' — see '.$this->errorLog);
        }
    }
}
