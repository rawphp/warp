<?php

declare(strict_types=1);

namespace RawPHP\Warp\Db;

use RawPHP\Warp\Support\Dirs;
use RawPHP\Warp\Support\Stderr;
use RuntimeException;

/**
 * One place in the machine-wide budget of worker mysqlds.
 *
 * The budget is `$max` lock files under one directory shared by every checkout
 * on the machine. A worker holds an exclusive flock on one of them for as long
 * as its mysqld lives; when every file is locked, the next worker waits. The
 * kernel drops the lock when the process dies, so a crashed worker never
 * leaves a slot taken.
 *
 * @internal Package snapshot-DB plumbing; not host-facing.
 */
final class ServerSlot
{
    private const POLL_US = 200_000;

    /** @param resource|null $handle */
    private function __construct(private $handle) {}

    /** Take a free slot of $max under $dir, waiting while all are held. $max 0 = no budget. */
    public static function take(int $max, string $dir): self
    {
        if ($max <= 0) {
            return new self(null);
        }

        Dirs::ensure($dir);
        $waiting = false;

        while (true) {
            for ($i = 0; $i < $max; $i++) {
                $file = $dir.'/slot-'.$i.'.lock';
                $handle = @fopen($file, 'c');

                if ($handle === false) {
                    throw new RuntimeException('[warp] cannot open mysqld slot '.$file);
                }

                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    return new self($handle);
                }

                fclose($handle);
            }

            if (! $waiting) {
                Stderr::write("[warp] all {$max} mysqld slots are in use by other test processes; waiting for one (WARP_DB_MAX_SERVERS)\n");
                $waiting = true;
            }

            usleep(self::POLL_US);
        }
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }
}
