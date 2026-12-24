<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\ConfigurationUrlParser;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;

/**
 * Finds out which server the snapshot build would migrate, before it does.
 *
 * TCP mode only; on a Unix socket nothing checks the target. Over TCP a url, a read
 * or write host, a hard-coded host, a cached config or another default connection
 * all beat the DB_HOST and DB_PORT that Warp passes in, and lead `migrate --force`
 * to a real server. So a process with the build's environment and directory boots
 * the app, resolves the connection as Laravel would, and reports every address that
 * is not Warp's own; the file of an sqlite connection is one too. It reads config
 * only; anything short of a clean report stops the build.
 *
 * @internal Package snapshot-DB plumbing; not host-facing.
 */
final class BuildTargetCheck
{
    /** Starts the report line; the app may print whatever it likes around it. */
    private const REPORT = '[warp-build-target] ';

    /** @return list<string> to run just as the build command would be */
    public static function command(SnapshotConfig $config, int $port): array
    {
        return [
            PHP_BINARY,
            '-r',
            'require $argv[1]; \\'.self::class.'::report($argv[2], (int) $argv[3], array_slice($argv, 4));',
            '--',
            dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php',
            $config->connection,
            (string) $port,
            ...$config->buildCommand,
        ];
    }

    /** Throws unless $output, from {@see command()}, says that every address is Warp's. */
    public static function verify(string $output, int $port): void
    {
        $at = strrpos($output, self::REPORT);
        $strangers = $at === false ? null : json_decode(strtok(substr($output, $at + strlen(self::REPORT)), "\n"), true);

        if ($strangers === []) {
            return;
        }

        if (! is_array($strangers)) {
            throw new RuntimeException(
                '[warp] cannot tell which server the snapshot build would use in TCP mode: the app did not boot, or it '
                ."stopped the process. Nothing was migrated. Its output:\n".substr($output, -2000),
            );
        }

        throw new RuntimeException(
            "[warp] the snapshot build would not run on Warp's own mysqld (127.0.0.1:{$port}): connection "
            .implode(', ', $strangers).'. Nothing was migrated. In TCP mode every host and port of the connection must '
            .'come from DB_HOST and DB_PORT, any url from DB_URL, and the default connection from DB_CONNECTION. Set the '
            ."variable that leads elsewhere in warp.db.build_env ('' for a url, '127.0.0.1' for a host), and run "
            .'`php artisan config:clear` if the config is cached.',
        );
    }

    /**
     * The child's side: boot the app in the working directory and print the report.
     *
     * @param  list<string>  $buildCommand
     */
    public static function report(string $connection, int $port, array $buildCommand): void
    {
        // Laravel picks the .env file by --env, and artisan the connection by --database.
        $_SERVER['argv'] = $buildCommand;

        $app = require getcwd().'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        $config = $app->make('config');
        $used = (new ArgvInput($buildCommand))->getParameterOption('--database') ?: $config->get('database.default');
        $strangers = [];

        foreach (array_unique([$connection, (string) $used]) as $name) {
            $settings = (new ConfigurationUrlParser)->parseConfiguration((array) $config->get("database.connections.{$name}"));

            if (($settings['driver'] ?? null) === 'sqlite') {
                // No server at all, but `migrate --force` would run on that file just the same.
                $strangers[] = "'{$name}' goes to ".($settings['database'] ?? '(no file)');

                continue;
            }

            foreach (self::strangers($settings, $port) as $role => $address) {
                $strangers[] = "'{$name}'{$role} goes to {$address}";
            }
        }

        echo "\n", self::REPORT, json_encode($strangers, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";
    }

    /**
     * The first address per role that is not 127.0.0.1:$port. Laravel merges a read,
     * write or direct entry over the connection's own settings, and takes a random
     * one from a list, so every entry counts.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, string>
     */
    private static function strangers(array $settings, int $port): array
    {
        $strangers = [];
        $candidates = ['' => [[]]];

        foreach (['read', 'write', 'direct'] as $role) {
            if (isset($settings[$role])) {
                $entry = (array) $settings[$role];
                $candidates[" ({$role})"] = isset($entry[0]) ? $entry : [$entry];
            }
        }

        foreach ($candidates as $role => $entries) {
            foreach ($entries as $entry) {
                $address = self::strangerIn(array_merge($settings, (array) $entry), $port);

                if ($address !== null) {
                    $strangers[$role] ??= $address;
                }
            }
        }

        return $strangers;
    }

    /** @param  array<string, mixed>  $settings */
    private static function strangerIn(array $settings, int $port): ?string
    {
        if (! empty($settings['unix_socket'])) {
            return (string) $settings['unix_socket']; // beats host and port
        }

        $actualPort = $settings['port'] ?? 3306;

        // Exactly 127.0.0.1: PHP's MySQL client takes "localhost" for the machine's own socket.
        foreach ((array) ($settings['host'] ?? null) ?: ['(no host)'] as $host) {
            if ($host !== '127.0.0.1' || (string) $actualPort !== (string) $port) {
                return $host.':'.$actualPort;
            }
        }

        return null;
    }
}
