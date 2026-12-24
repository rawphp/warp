<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use RuntimeException;
use Throwable;

/**
 * A mysqld (or mysqladmin) that this process started and cannot end. Another one
 * would be left behind the same way, so nothing that catches this may start one.
 *
 * @internal Not a host-facing API.
 */
final class UnstoppableMysqld extends RuntimeException
{
    public static function process(string $name, int $pid, string $why): self
    {
        return new self(
            "[warp] cannot stop {$name} (pid {$pid}): {$why}. "
            .'Inside a sandbox AppArmor can refuse every signal to /usr/sbin/mysqld; if so, point WARP_DB_MYSQLD at a copy of mysqld outside /usr/sbin.',
        );
    }

    /** The same news, told after the failure that it was to be stopped for. */
    public function after(Throwable $failure): self
    {
        return new self($failure->getMessage()."\n".$this->getMessage(), previous: $failure);
    }

    /** The one in $e's chain of previous exceptions, if any. */
    public static function behind(Throwable $e): ?self
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof self) {
                return $e;
            }
        }

        return null;
    }
}
