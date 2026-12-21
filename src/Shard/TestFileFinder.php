<?php

declare(strict_types=1);

namespace RawPHP\Warp\Shard;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use SebastianBergmann\FileIterator\ExcludeIterator;
use SebastianBergmann\FileIterator\Iterator as FileIteratorFilter;

/**
 * @internal Filesystem test-file walk for shard CLI; not a host-facing API.
 */
final class TestFileFinder
{
    /**
     * PHPUnit's default suffixes for path arguments (vendor Merger.php:866).
     *
     * @var list<string>
     */
    public const DEFAULT_SUFFIXES = ['Test.php', '.phpt'];

    /**
     * Paths come back in the form they were given. Consumers that compare
     * paths to stored timing keys canonicalize them at that boundary.
     *
     * Directory walking is delegated to phpunit/php-file-iterator's own
     * Iterator/ExcludeIterator (the same classes PHPUnit's Facade composes),
     * so symlink-following, suffix matching, and hidden-directory exclusion
     * stay in parity with what phpunit itself discovers. The top-level path
     * is passed through as given rather than via the package's Factory (which
     * would realpath() it during wildcard resolution and break the
     * given-path-form contract above). Only the excluder gets the resolved
     * path, which php-file-iterator 7.0.1+ needs to find hidden directories
     * below the walked one.
     *
     * @param  list<string>  $paths
     * @param  list<string>|string  $suffix
     * @return list<string>
     */
    public static function find(array $paths, array|string $suffix = self::DEFAULT_SUFFIXES): array
    {
        $suffixes = is_array($suffix) ? $suffix : [$suffix];

        if ($suffixes === [] || in_array('', $suffixes, true)) {
            throw new RuntimeException('[warp] test file suffix must not be empty');
        }

        $files = [];

        foreach ($paths as $path) {
            $clean = rtrim($path, DIRECTORY_SEPARATOR);

            if (is_file($clean)) {
                $files[] = $clean;

                continue;
            }

            if (! is_dir($clean)) {
                throw new RuntimeException('[warp] no such test path: '.$path);
            }

            $iterator = self::iterator($clean, $suffixes);

            foreach ($iterator as $file) {
                $files[] = $file->getPathname();
            }
        }

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    /**
     * Whether the excluder's second constructor parameter is the string base
     * path php-file-iterator 7.0.1+ added, rather than the exclude list. The
     * check reads that parameter's type, not the parameter count, so a later
     * release that appends an optional parameter keeps the 7.0.1 shape.
     *
     * @param  class-string  $excluder
     */
    public static function excluderTakesBasePath(string $excluder = ExcludeIterator::class): bool
    {
        $basePath = (new ReflectionMethod($excluder, '__construct'))->getParameters()[1] ?? null;
        $type = $basePath?->getType();

        return $type instanceof ReflectionNamedType && $type->getName() === 'string';
    }

    /**
     * php-file-iterator 7.0.1 (PHPUnit 13) moved the base path from the
     * suffix filter to the excluder, which now prunes hidden directories
     * relative to it. Earlier releases (PHPUnit 11/12) take it on the filter.
     *
     * @param  list<string>  $suffixes
     */
    private static function iterator(string $directory, array $suffixes): FileIteratorFilter
    {
        $walk = new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::FOLLOW_SYMLINKS | FilesystemIterator::SKIP_DOTS,
        );

        if (self::excluderTakesBasePath()) {
            return new FileIteratorFilter(
                new RecursiveIteratorIterator(new ExcludeIterator($walk, (string) realpath($directory), [])),
                $suffixes,
            );
        }

        return new FileIteratorFilter(
            $directory,
            new RecursiveIteratorIterator(new ExcludeIterator($walk, [])),
            $suffixes,
        );
    }
}
