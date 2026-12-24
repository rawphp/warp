<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use RawPHP\Warp\Support\Dirs;
use RuntimeException;

/**
 * Run the host app's migrate/seed command against a throwaway build mysqld
 * by injecting DB_* env vars. No snapshot lock or datadir I/O — those stay on
 * {@see GoldenSnapshotBuilder} / {@see SnapshotDatabaseManager}.
 *
 * @internal Package snapshot-DB plumbing; not host-facing.
 */
final class SnapshotBuildRunner
{
    /**
     * Spawn $config->buildCommand in $config->appBasePath with connection
     * env pointed at $socket / $database, or in TCP mode at $port on 127.0.0.1.
     * Throws on spawn or non-zero exit, and in TCP mode before the spawn when the
     * app's config leads anywhere but that port ({@see BuildTargetCheck}).
     */
    public static function run(SnapshotConfig $config, string $socket, string $database, ?int $port = null): void
    {
        // TCP mode is for machines where the system temp dir may be closed.
        $logDir = $config->tcp ? $config->runtimeDir : sys_get_temp_dir();
        Dirs::ensure($logDir);
        $log = $logDir.'/warp-build-'.getmypid().'.log';

        $env = array_merge(getenv(), [
            'DB_CONNECTION' => $config->connection,
            'DB_SOCKET' => $socket,
            'DB_DATABASE' => $database,
            'DB_USERNAME' => 'root',
            'DB_PASSWORD' => '',
            ...($config->tcp ? [
                'DB_HOST' => '127.0.0.1',
                'DB_PORT' => (string) $port,
                // A url beats host and port in Laravel's connection config.
                'DB_URL' => '',
                'DATABASE_URL' => '',
            ] : []),
        ], $config->buildEnv);

        if ($config->tcp) {
            // The exit code adds nothing: only a clean report passes.
            self::spawn(BuildTargetCheck::command($config, (int) $port), $config, $env, $log);
            BuildTargetCheck::verify((string) file_get_contents($log), (int) $port);
        }

        $exit = self::spawn($config->buildCommand, $config, $env, $log);

        if ($exit !== 0) {
            throw new RuntimeException(
                "[warp] snapshot build command exited {$exit}:\n".substr((string) file_get_contents($log), -2000),
            );
        }
    }

    /**
     * Run $command to its end in the app, with its output in $log.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private static function spawn(array $command, SnapshotConfig $config, array $env, string $log): int
    {
        if ($config->tcp) {
            // proc_open drops variables with an empty value, and the app's .env would
            // then fill them in: a DB_URL from there leads the build to a real server.
            $empty = array_keys(array_filter($env, static fn (mixed $value): bool => (string) $value === ''));
            $command = ['/usr/bin/env', ...array_map(static fn (string $name): string => $name.'=', $empty), ...$command];
        }

        $process = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $log, 'w'],
            2 => ['file', $log, 'a'],
        ], $pipes, $config->appBasePath, $env);

        if ($process === false) {
            throw new RuntimeException('[warp] failed to spawn the snapshot build command');
        }

        return proc_close($process);
    }
}
