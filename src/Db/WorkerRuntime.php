<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use RawPHP\Warp\Support\Dirs;

/**
 * Per-worker snapshot clone + throwaway mysqld lifecycle.
 *
 * Owns the worker directory layout (owner.pid, datadir, socket, error log),
 * CoW clone from golden, and start/stop/recycle. Process-global provisioning
 * policy and Laravel connection rebinding stay on {@see SnapshotDatabaseManager}.
 *
 * @internal Package snapshot-DB plumbing; not host-facing.
 */
final class WorkerRuntime
{
    private function __construct(
        private readonly string $workerDir,
        private MysqldServer $server,
        private readonly CopyOnWriteCloner $cloner,
        private readonly MysqlBinaries $binaries,
        private readonly string $goldenDatadir,
        private readonly ServerSlot $slot,
    ) {}

    /**
     * Create a unique worker dir under $runtimeDir, clone golden into it,
     * and start a throwaway mysqld on a unix socket.
     *
     * A failed clone or start removes the worker dir before rethrowing: the
     * owner (this process) stays alive, so {@see DeadWorkerSweep} never would.
     *
     * The worker owns $slot from here: it gives it back on a failed provision
     * and on {@see shutdown()}, and keeps it through {@see recycle()}.
     */
    public static function provision(
        string $runtimeDir,
        MysqlBinaries $binaries,
        CopyOnWriteCloner $cloner,
        string $goldenDatadir,
        ?ServerSlot $slot = null,
    ): self {
        $slot ??= ServerSlot::take(0, '');
        $workerDir = $runtimeDir.'/w'.getmypid().'-'.bin2hex(random_bytes(3));
        $server = null;

        try {
            Dirs::ensure($workerDir);
            file_put_contents($workerDir.'/owner.pid', (string) getmypid());

            $cloner->clone($goldenDatadir, $workerDir.'/datadir');

            $server = self::newServer($binaries, $workerDir);
            $server->start();
        } catch (\Throwable $e) {
            self::discard($server, $workerDir);
            $slot->release();

            throw $e;
        }

        return new self($workerDir, $server, $cloner, $binaries, $goldenDatadir, $slot);
    }

    /**
     * Fresh committed state: stop mysqld, throw the datadir away, re-clone
     * from golden, and start a new server (sub-second on CoW filesystems).
     */
    public function recycle(): void
    {
        $this->server->stop();
        Dirs::delete($this->workerDir.'/datadir');
        $this->cloner->clone($this->goldenDatadir, $this->workerDir.'/datadir');

        $this->server = self::newServer($this->binaries, $this->workerDir);
        $this->server->start();
    }

    /** Stop mysqld, delete the whole worker directory, and give the slot back. */
    public function shutdown(): void
    {
        try {
            try {
                $this->server->stop();
            } finally {
                Dirs::delete($this->workerDir);
            }
        } finally {
            $this->slot->release();
        }
    }

    public function socket(): string
    {
        return $this->server->socket();
    }

    public function workerDir(): string
    {
        return $this->workerDir;
    }

    public function server(): MysqldServer
    {
        return $this->server;
    }

    /** Best-effort teardown on a failure path; never masks the caller's exception. */
    private static function discard(?MysqldServer $server, string $workerDir): void
    {
        try {
            $server?->stop();
        } catch (\Throwable) {
        }

        try {
            Dirs::delete($workerDir);
        } catch (\Throwable) {
        }
    }

    private static function newServer(MysqlBinaries $binaries, string $workerDir): MysqldServer
    {
        return new MysqldServer(
            $binaries,
            $workerDir.'/datadir',
            $workerDir.'/mysql.sock',
            $workerDir.'/error.log',
        );
    }
}
