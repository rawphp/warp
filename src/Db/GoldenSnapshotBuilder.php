<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use RawPHP\Warp\Support\Dirs;
use RuntimeException;
use Throwable;

/**
 * @internal Golden snapshot build pipeline; not a host-facing API.
 */
final class GoldenSnapshotBuilder
{
    public function __construct(
        private readonly MysqlBinaries $binaries,
        private readonly SnapshotStore $store,
        private readonly bool $tcp = false,
    ) {}

    /**
     * Build the golden datadir for $key: initialize, boot, create the database,
     * run $seed against it, shut down CLEANLY, promote atomically.
     *
     * @param  callable(string, string, int|null): void  $seed  receives (socket, database, port): the socket is empty in TCP mode, the port null in socket mode
     */
    public function build(string $key, string $database, callable $seed): void
    {
        $this->store->withLock($key, function () use ($key, $database, $seed): void {
            if ($this->store->exists($key)) {
                return; // another worker built it while we waited on the lock
            }

            $this->store->deleteLeftoverStaging($key);
            $staging = $this->store->stagingPath($key);
            Dirs::delete($staging);
            Dirs::ensure($staging);

            $server = $this->newServer($staging);
            $socket = $server->socket();

            try {
                $server->initialize();
                $server->start();
                $server->createDatabase($database);
                $seed($socket, $database, $server->port());
                // Clean shutdown is mandatory: clones must start without crash recovery.
                $server->stop();

                $this->verifySchemaLanded($staging, $database);
            } catch (Throwable $e) {
                $e = $server->stopAfter($e);

                try {
                    Dirs::delete($staging);
                } catch (Throwable) {
                    // The next build of any snapshot deletes it, whichever process that is; $e is what to report.
                }
                self::removeSocket($socket);

                throw $e;
            }

            self::removeSocket($socket);
            Dirs::delete($staging.'/tmp'); // TCP mode's mysqld temp dir; no part of a snapshot

            file_put_contents($staging.'/meta.json', json_encode([
                'key' => $key,
                'database' => $database,
                'mysqld_version' => $this->binaries->version(),
                'format' => SnapshotKey::FORMAT,
                'built_at' => date('c'),
            ], JSON_PRETTY_PRINT));

            $this->store->promote($staging, $key);
        });
    }

    private function newServer(string $staging): MysqldServer
    {
        if ($this->tcp) {
            return MysqldServer::tcp(
                $this->binaries,
                $staging.'/datadir',
                $staging.'/tmp',
                $staging.'/build-error.log',
            );
        }

        return new MysqldServer(
            $this->binaries,
            $staging.'/datadir',
            // /tmp keeps the build socket under macOS's 104-byte sun_path cap.
            '/tmp/warp-gb'.getmypid().'-'.bin2hex(random_bytes(3)).'.sock',
            $staging.'/build-error.log',
        );
    }

    private static function removeSocket(string $socket): void
    {
        if ($socket !== '') {
            @unlink($socket);
        }
    }

    /**
     * Trust but verify: the build subprocess can exit 0 while having migrated
     * against the wrong server entirely (e.g. a host/port footgun bypassing the
     * intended build-time socket). Confirm the target schema actually has tables
     * in this datadir before letting the caller promote it as golden.
     */
    private function verifySchemaLanded(string $staging, string $database): void
    {
        $schemaDir = $staging.'/datadir/'.$database;

        if (! is_dir($schemaDir)) {
            throw new RuntimeException(
                "[warp] golden build produced no schema directory for database '{$database}' — the build subprocess likely migrated against the wrong server",
            );
        }

        $tables = array_filter(
            scandir($schemaDir) ?: [],
            static fn (string $entry): bool => ! in_array($entry, ['.', '..', 'db.opt'], true),
        );

        if ($tables === []) {
            $wiring = $this->tcp ? 'DB_HOST/DB_PORT' : 'DB_SOCKET/unix_socket';

            throw new RuntimeException(
                "[warp] golden build database '{$database}' has no tables in the built datadir — the build subprocess likely migrated against the wrong server (check {$wiring} wiring)",
            );
        }
    }
}
