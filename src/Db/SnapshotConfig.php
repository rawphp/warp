<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use Closure;
use Fidry\CpuCoreCounter\CpuCoreCounter;
use Illuminate\Foundation\Application;
use RuntimeException;

/**
 * @internal Resolved WARP_DB config value object; not a host-facing API.
 */
final class SnapshotConfig
{
    /**
     * @param  list<string>  $hashPaths
     * @param  list<string>  $buildCommand
     * @param  array<string, string>  $buildEnv
     */
    public function __construct(
        public readonly string $connection,
        public readonly string $database,
        public readonly array $hashPaths,
        public readonly array $buildCommand,
        public readonly array $buildEnv,
        public readonly string $snapshotDir,
        public readonly string $runtimeDir,
        public readonly string $appBasePath,
        public readonly ?string $mysqldBinary,
        public readonly int $maxServers,
        public readonly string $slotsDir,
        public readonly bool $tcp = false,
    ) {}

    /** @param  (Closure(): bool)|null  $unixSocketsWork  test seam; null asks the machine */
    public static function fromApplication(Application $app, ?Closure $unixSocketsWork = null): self
    {
        $config = $app->make('config');
        $base = $app->basePath();

        $connection = $config->get('warp.db.connection') ?? $config->get('database.default');
        $driver = $config->get("database.connections.{$connection}.driver");

        if ($driver !== 'mysql') {
            throw new RuntimeException(
                "[warp] WARP_DB needs a mysql connection — '{$connection}' uses driver '{$driver}'. Set warp.db.connection.",
            );
        }

        $database = $config->get('warp.db.database')
            ?? $config->get("database.connections.{$connection}.database");

        if (! is_string($database) || $database === '') {
            throw new RuntimeException("[warp] no database name configured for connection '{$connection}'.");
        }

        $tcp = self::tcp($unixSocketsWork ?? self::unixSocketsWork(...));

        // Where Unix sockets are closed, /tmp usually is too: TCP mode stays inside the app.
        $runtimeDir = (getenv('WARP_DB_RUNTIME_DIR') ?: null)
            ?? $config->get('warp.db.runtime_dir')
            ?? ($tcp ? $base.'/.warp/run' : '/tmp/warp-db');

        return new self(
            connection: $connection,
            database: $database,
            hashPaths: $config->get('warp.db.hash_paths') ?? [
                $base.'/database/migrations',
                $base.'/database/seeders',
            ],
            buildCommand: $config->get('warp.db.build_command') ?? [PHP_BINARY, 'artisan', 'migrate', '--force'],
            buildEnv: $config->get('warp.db.build_env') ?? [],
            snapshotDir: (getenv('WARP_DB_SNAPSHOT_DIR') ?: null)
                ?? $config->get('warp.db.snapshot_dir')
                ?? $base.'/.warp/snapshots',
            runtimeDir: $runtimeDir,
            appBasePath: $base,
            mysqldBinary: (getenv('WARP_DB_MYSQLD') ?: null) ?? $config->get('warp.db.mysqld'),
            maxServers: self::maxServers($config->get('warp.db.max_servers')),
            slotsDir: (getenv('WARP_DB_SLOTS_DIR') ?: null)
                ?? $config->get('warp.db.slots_dir')
                ?? ($tcp ? $runtimeDir.'/slots' : '/tmp/warp-db-slots'),
            tcp: $tcp,
        );
    }

    /**
     * WARP_DB_TCP: 1 = mysqld on a loopback port, 0 = on a Unix socket. Unset, the
     * socket is used wherever one can be created.
     *
     * @param  Closure(): bool  $unixSocketsWork
     */
    private static function tcp(Closure $unixSocketsWork): bool
    {
        $value = (string) getenv('WARP_DB_TCP');

        return match ($value) {
            '' => ! $unixSocketsWork(),
            '1', 'on', 'true' => true,
            '0', 'off', 'false' => false,
            default => throw new RuntimeException('[warp] WARP_DB_TCP must be 1 or 0, got '.var_export($value, true)),
        };
    }

    /**
     * Whether this process may create an AF_UNIX socket; a sandbox can refuse the
     * socket() call itself. Connecting to a path that cannot exist creates the
     * socket first and leaves nothing behind. PHP reports a refused socket() with
     * errno 0, and a failed connect with the errno of connect().
     */
    private static function unixSocketsWork(): bool
    {
        $errno = 0;
        $probe = @stream_socket_client('unix:///dev/null/warp-probe', $errno, $error, 1);

        return $probe !== false || $errno !== 0;
    }

    /**
     * Worker mysqlds allowed at once across the machine: WARP_DB_MAX_SERVERS, else
     * warp.db.max_servers, else one per CPU core (Pest's default worker count, so one
     * full parallel run fits and a second one waits). 0 = no budget.
     */
    private static function maxServers(mixed $configured): int
    {
        $value = getenv('WARP_DB_MAX_SERVERS');
        $value = $value === false || $value === '' ? $configured : $value;

        if ($value === null) {
            return self::cpuCores();
        }

        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new RuntimeException('[warp] WARP_DB_MAX_SERVERS must be a whole number, got '.var_export($value, true));
        }

        return (int) $value;
    }

    /** CPU cores via Pest's own counter; no budget when it is not installed or cannot tell. */
    private static function cpuCores(): int
    {
        if (! class_exists(CpuCoreCounter::class)) {
            return 0;
        }

        try {
            return (new CpuCoreCounter)->getCount();
        } catch (\Throwable) {
            return 0;
        }
    }
}
