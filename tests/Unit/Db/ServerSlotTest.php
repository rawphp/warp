<?php

declare(strict_types=1);

use RawPHP\Warp\Db\ServerSlot;
use RawPHP\Warp\Support\Dirs;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/warp-slots-'.bin2hex(random_bytes(4));
});

afterEach(function () {
    Dirs::delete($this->dir);
});

/** True when slot $i under $dir is held by someone (a non-blocking flock fails). */
function slotHeld(string $dir, int $i): bool
{
    $handle = fopen($dir.'/slot-'.$i.'.lock', 'c');
    $free = flock($handle, LOCK_EX | LOCK_NB);
    fclose($handle);

    return ! $free;
}

/** Start a PHP process that holds one of $max slots under $dir for $seconds. */
function holdSlotInChild(string $dir, int $max, float $seconds)
{
    $autoload = dirname(__DIR__, 3).'/vendor/autoload.php';
    $code = sprintf(
        'require %s; $s = RawPHP\Warp\Db\ServerSlot::take(%d, %s); echo "held\n"; usleep(%d);',
        var_export($autoload, true),
        $max,
        var_export($dir, true),
        (int) ($seconds * 1_000_000),
    );

    $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect(trim((string) fgets($pipes[1])))->toBe('held');

    return $process;
}

it('frees the slot when its holder is killed, even while a child the holder spawned lives on', function () {
    // The holder spawns a long-lived child the way MysqldServer::start() spawns mysqld.
    $autoload = dirname(__DIR__, 3).'/vendor/autoload.php';
    $code = sprintf(
        'require %s; $s = RawPHP\Warp\Db\ServerSlot::take(1, %s);'
        .' $c = proc_open(["sleep", "30"], [0 => ["file", "/dev/null", "r"], 1 => ["file", "/dev/null", "a"], 2 => ["file", "/dev/null", "a"]], $p);'
        .' echo proc_get_status($c)["pid"], "\n"; sleep(30);',
        var_export($autoload, true),
        var_export($this->dir, true),
    );

    $holder = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $childPid = (int) trim((string) fgets($pipes[1]));

    try {
        expect($childPid)->toBeGreaterThan(0)
            ->and(slotHeld($this->dir, 0))->toBeTrue();

        proc_terminate($holder, 9);
        $deadline = microtime(true) + 5;
        while (proc_get_status($holder)['running'] && microtime(true) < $deadline) {
            usleep(20_000);
        }

        expect(posix_kill($childPid, 0))->toBeTrue('the child should outlive its killed holder')
            ->and(slotHeld($this->dir, 0))->toBeFalse();
    } finally {
        if ($childPid > 0) {
            posix_kill($childPid, 9);
        }
        proc_close($holder);
    }
});

it('takes no lock when the budget is unlimited', function () {
    $slot = ServerSlot::take(0, $this->dir);
    $slot->release();

    expect(is_dir($this->dir))->toBeFalse();
});

it('holds a slot until released', function () {
    $slot = ServerSlot::take(2, $this->dir);

    expect(slotHeld($this->dir, 0))->toBeTrue()
        ->and(slotHeld($this->dir, 1))->toBeFalse();

    $slot->release();

    expect(slotHeld($this->dir, 0))->toBeFalse();
});

it('takes the next free slot when one is held elsewhere', function () {
    $child = holdSlotInChild($this->dir, 2, 2.0);

    $started = microtime(true);
    $slot = ServerSlot::take(2, $this->dir);

    expect(microtime(true) - $started)->toBeLessThan(0.5)
        ->and(slotHeld($this->dir, 0))->toBeTrue()
        ->and(slotHeld($this->dir, 1))->toBeTrue();

    $slot->release();
    proc_close($child);
});

it('waits for a slot while every slot is held, and gets one when the holder exits', function () {
    $child = holdSlotInChild($this->dir, 1, 1.0);

    $started = microtime(true);
    $slot = ServerSlot::take(1, $this->dir);
    $waited = microtime(true) - $started;

    expect($waited)->toBeGreaterThan(0.5)
        ->and(slotHeld($this->dir, 0))->toBeTrue();

    $slot->release();
    proc_close($child);
});
