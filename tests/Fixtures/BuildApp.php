<?php

declare(strict_types=1);

namespace RawPHP\Warp\Tests\Fixtures;

use Composer\Autoload\ClassLoader;
use RawPHP\Warp\Support\Dirs;
use ReflectionClass;

/**
 * A small real Laravel app on disk, for build commands that go through Laravel's
 * own .env and connection config on their way to the database.
 */
final class BuildApp
{
    /** A connection wired the way the README asks for. */
    public const WIRED = <<<'PHP'
        'driver' => 'mysql',
        'url' => env('DB_URL'),
        'host' => env('DB_HOST', '127.0.0.1'),
        'port' => env('DB_PORT', '3306'),
        'unix_socket' => env('DB_SOCKET', ''),
        'database' => env('DB_DATABASE', 'laravel'),
        'username' => env('DB_USERNAME', 'root'),
        'password' => env('DB_PASSWORD', ''),
        PHP;

    /**
     * @param  string  $connection  PHP source of the settings; a later key wins over an earlier one
     * @param  string  $default  PHP source of database.default
     */
    public static function write(
        string $dir,
        string $connection = self::WIRED,
        string $env = '',
        string $name = 'mysql',
        string $default = "env('DB_CONNECTION')",
    ): void {
        foreach (['bootstrap/cache', 'config', 'database/migrations', 'storage/framework/views', 'storage/logs'] as $sub) {
            Dirs::ensure($dir.'/'.$sub);
        }

        $autoload = var_export(dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php', true);

        file_put_contents($dir.'/.env', "APP_KEY=base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=\n".$env);
        file_put_contents($dir.'/bootstrap/app.php', <<<'PHP'
            <?php
            return Illuminate\Foundation\Application::configure(basePath: dirname(__DIR__))->withExceptions()->create();
            PHP);
        file_put_contents($dir.'/artisan', <<<PHP
            <?php
            require {$autoload};
            exit((require __DIR__.'/bootstrap/app.php')->handleCommand(new Symfony\Component\Console\Input\ArgvInput));
            PHP);
        file_put_contents($dir.'/config/database.php', <<<PHP
            <?php
            return ['default' => {$default}, 'connections' => [
                '{$name}' => [
            {$connection}
                ],
                'elsewhere' => ['driver' => 'mysql', 'host' => 'default.example', 'port' => 3306, 'database' => 'app'],
                'sqlite' => ['driver' => 'sqlite', 'database' => dirname(__DIR__).'/database/real.sqlite'],
            ], 'migrations' => ['table' => 'migrations']];
            PHP);
        file_put_contents($dir.'/database/migrations/2026_01_01_000000_create_marks.php', <<<'PHP'
            <?php
            return new class extends Illuminate\Database\Migrations\Migration {
                public function up(): void
                {
                    Illuminate\Support\Facades\Schema::create('marks', fn ($table) => $table->id());
                }
            };
            PHP);
    }
}
