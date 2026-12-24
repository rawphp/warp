<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use Illuminate\Foundation\Application;

/**
 * Process-global WARP_DB provisioning: ensure golden snapshot, hand each
 * process a {@see WorkerRuntime}, rebind the Laravel connection.
 *
 * Host-facing surface: {@see apply()}, {@see recycle()}, {@see shutdown()},
 * {@see provisioned()}. Build-command subprocess lives in
 * {@see SnapshotBuildRunner}; per-worker mysqld lifecycle in {@see WorkerRuntime}.
 */
final class SnapshotDatabaseManager
{
    private static ?self $instance = null;

    /** Set once this process could not stop a mysqld: every later {@see apply()} would leave one more behind. */
    private static ?UnstoppableMysqld $unstoppable = null;

    private function __construct(
        private readonly SnapshotConfig $config,
        private WorkerRuntime $worker,
    ) {}

    /** Provision once per process, then point $app's connection at the clone. */
    public static function apply(Application $app): void
    {
        if (self::$unstoppable !== null) {
            throw self::$unstoppable;
        }

        try {
            self::$instance ??= self::boot($app);
        } catch (\Throwable $e) {
            throw self::remember($e);
        }

        self::$instance->applyConnectionConfig($app);
    }

    public static function provisioned(): bool
    {
        return self::$instance !== null;
    }

    /** Fresh committed state: throw the clone away and re-clone from golden (sub-second). */
    public static function recycle(Application $app): void
    {
        $self = self::$instance;

        if ($self === null) {
            return;
        }

        $app->make('db')->purge($self->config->connection);

        try {
            $self->worker->recycle();
        } catch (\Throwable $e) {
            // A broken instance must never be reused: the next apply() re-boots fresh.
            // Stop its mysqld and remove its dir first: this process stays alive,
            // so DeadWorkerSweep would never reap them.
            try {
                $self->worker->shutdown();
            } catch (\Throwable) {
                // Keep the original failure; it is what the test run reports.
            }

            self::$instance = null;

            throw self::remember($e);
        }

        $self->applyConnectionConfig($app);
    }

    public static function shutdown(): void
    {
        if (self::$instance === null) {
            return;
        }

        try {
            self::$instance->worker->shutdown();
        } catch (\Throwable $e) {
            throw self::remember($e);
        } finally {
            self::$instance = null;
        }
    }

    /**
     * What to throw for $e. A mysqld that cannot be stopped comes first, also when
     * the clean-up after it failed too, as it can under a mysqld that keeps running.
     */
    private static function remember(\Throwable $e): \Throwable
    {
        return (self::$unstoppable = UnstoppableMysqld::behind($e)) ?? $e;
    }

    private static function boot(Application $app): self
    {
        $config = SnapshotConfig::fromApplication($app);
        $binaries = MysqlBinaries::discover($config->mysqldBinary);
        $store = new SnapshotStore($config->snapshotDir);
        $cloner = new CopyOnWriteCloner;

        $key = SnapshotKey::compute($config->hashPaths, $binaries->version(), $config->database, $config->buildCommand);

        if (! $store->exists($key)) {
            (new GoldenSnapshotBuilder($binaries, $store, $config->tcp))->build(
                $key,
                $config->database,
                static fn (string $socket, string $database, ?int $port = null) => SnapshotBuildRunner::run($config, $socket, $database, $port),
            );
        }

        touch($store->path($key)); // LRU marker for prune()
        $store->prune(keep: 3);
        DeadWorkerSweep::run($config->runtimeDir);

        $worker = WorkerRuntime::provision(
            $config->runtimeDir,
            $binaries,
            $cloner,
            $store->datadir($key),
            ServerSlot::take($config->maxServers, $config->slotsDir),
            $config->tcp,
        );

        register_shutdown_function(static function (): void {
            self::shutdown();
        });

        return new self($config, $worker);
    }

    /** Point the app's connection at our throwaway mysqld; per-test transactions unchanged. */
    private function applyConnectionConfig(Application $app): void
    {
        $connection = $this->config->connection;
        $repository = $app->make('config');

        $settings = (array) $repository->get("database.connections.{$connection}");

        if ($this->config->tcp) {
            // Laravel lets each of these override host and port. A socket beats them
            // all, but on TCP they would lead the tests to a real server. The build
            // target check does not stand in for this: it runs only when a build does.
            unset($settings['url'], $settings['read'], $settings['write'], $settings['direct']);
        }

        $repository->set("database.connections.{$connection}", array_merge(
            $settings,
            [
                ...($this->config->tcp
                    ? ['host' => '127.0.0.1', 'port' => $this->worker->port()]
                    : ['host' => 'localhost']),
                'unix_socket' => $this->worker->socket(),
                'database' => $this->config->database,
                'username' => 'root',
                'password' => '',
            ],
        ));
    }
}
