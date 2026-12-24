<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use RuntimeException;

/**
 * Says whether a TCP-mode worker is still alive to processes that cannot see its pid.
 *
 * In TCP mode the runtime directory is inside the app, and sandboxed commands
 * share it from pid namespaces of their own. There a pid from owner.pid names
 * nothing, or somebody else's process. A lock file has no such trouble: the
 * kernel holds the lock until the worker and its mysqld are both gone.
 *
 * @internal Package snapshot-DB plumbing; not host-facing.
 */
final class WorkerOwnerLock
{
    private const FILE = '/owner.lock';

    /**
     * Lock $workerDir for as long as the returned handle, or a child's copy of it, is open.
     *
     * @return resource
     */
    public static function hold(string $workerDir)
    {
        // No 'e' (close-on-exec): mysqld must inherit the lock, so that one which
        // outlives its worker still counts as alive.
        $handle = @fopen($workerDir.self::FILE, 'c');

        if ($handle === false || ! flock($handle, LOCK_EX)) {
            throw new RuntimeException('[warp] cannot lock '.$workerDir.self::FILE);
        }

        ftruncate($handle, 0);
        fwrite($handle, self::pidNamespace());
        fflush($handle);

        return $handle;
    }

    /**
     * True: the worker and its mysqld are gone. False: one of them lives in another
     * pid namespace. Null: the pids in $workerDir can be trusted to tell, because
     * the lock is held in this namespace, or there is no lock (socket mode).
     */
    public static function ownerGone(string $workerDir): ?bool
    {
        $handle = @fopen($workerDir.self::FILE, 're');

        if ($handle === false) {
            return null;
        }

        try {
            if (flock($handle, LOCK_SH | LOCK_NB)) {
                return true;
            }

            return stream_get_contents($handle) === self::pidNamespace() ? null : false;
        } finally {
            fclose($handle);
        }
    }

    /** Identity of this process's pid namespace; empty where the system has none (macOS). */
    private static function pidNamespace(): string
    {
        return (string) @readlink('/proc/self/ns/pid');
    }
}
