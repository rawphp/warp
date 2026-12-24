<?php

declare(strict_types=1);

use RawPHP\Warp\Db\CopyOnWriteCloner;
use RawPHP\Warp\Db\GoldenSnapshotBuilder;
use RawPHP\Warp\Db\MysqldServer;
use RawPHP\Warp\Db\SnapshotStore;
use RawPHP\Warp\Db\UnstoppableMysqld;
use RawPHP\Warp\Db\WorkerRuntime;
use RawPHP\Warp\Support\Dirs;
use RawPHP\Warp\Tests\Fixtures\FakeMysqld;

/** A TCP build or worker that fails while its mysqld may not be signalled. */
beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/warp-fail-tcp-'.bin2hex(random_bytes(4));
    $this->binaries = FakeMysqld::write($this->tmp);
    $this->unkillable = [];
    $this->refuseStop = fn () => MysqldServer::installTestSignal(function ($process, int $signal): bool {
        $this->unkillable[(int) $process] = $process;

        return $signal === 28;
    });
});

afterEach(function () {
    MysqldServer::installTestSignal(null);
    Dirs::installTestBeforeFsOp(null);
    foreach ($this->unkillable ?? [] as $process) {
        proc_terminate($process, 9);
        proc_close($process);
    }
    if (isset($this->tmp)) {
        Dirs::delete($this->tmp);
    }
});

it('reports a failed build together with the mysqld it left running', function (bool $cleanupFails) {
    $builder = new GoldenSnapshotBuilder($this->binaries, new SnapshotStore($this->tmp.'/snapshots'), tcp: true);
    $failure = new LogicException('the migration failed');
    $thrown = null;

    try {
        $builder->build('key', 'app_test', function () use ($failure, $cleanupFails): void {
            ($this->refuseStop)();
            if ($cleanupFails) {
                // As when the mysqld that is still running keeps writing there.
                Dirs::installTestBeforeFsOp(static fn (string $op, string $path) => str_contains($path, '.staging-')
                    ? throw new RuntimeException('directory not empty')
                    : null);
            }

            throw $failure;
        });
    } catch (Throwable $thrown) {
    }

    $pid = proc_get_status(reset($this->unkillable))['pid'];

    expect($thrown)->toBeInstanceOf(UnstoppableMysqld::class)
        ->and($thrown->getMessage())->toStartWith("the migration failed\n[warp] cannot stop mysqld (pid {$pid})")->toContain('WARP_DB_MYSQLD')
        ->and($thrown->getPrevious())->toBe($failure);
})->with(['and cleans up' => false, 'and cannot clean up' => true]);

it('deletes what earlier failed builds of the same snapshot left behind, before it builds', function (bool $stuck) {
    $store = new SnapshotStore($this->tmp.'/snapshots');
    $key = str_repeat('a', 64);
    $others = str_repeat('b', 64);
    // Named after the process that built them, which is never this one.
    $left = [$store->path($key).'.staging-1', $store->path($key).'.staging-2'];
    $kept = $store->path($others).'.staging-1';
    foreach ([...$left, $kept] as $dir) {
        Dirs::ensure($dir.'/datadir');
        file_put_contents($dir.'/datadir/ibdata1', 'x');
    }
    if ($stuck) {
        // Its mysqld still runs and writes there: no reason to refuse this build.
        Dirs::installTestBeforeFsOp(static fn (string $op, string $path) => str_starts_with($path, $left[0])
            ? throw new RuntimeException('directory not empty')
            : null);
    }
    $seen = null;
    $build = function () use (&$seen, $store, $key): void {
        (new GoldenSnapshotBuilder($this->binaries, $store, tcp: true))->build($key, 'app_test', function () use (&$seen): void {
            $seen = glob($this->tmp.'/snapshots/*.staging-*');

            throw new LogicException('the migration failed');
        });
    };

    expect($build)->toThrow(LogicException::class, 'the migration failed')
        ->and($seen)->toEqualCanonicalizing([...($stuck ? [$left[0]] : []), $store->stagingPath($key), $kept]);
})->with(['all of them' => false, 'but one that cannot be deleted' => true]);

it('reports a worker whose start broke off together with the mysqld it left running', function () {
    Dirs::ensure($this->tmp.'/golden');
    // Something other than mysqld ends start(), so mysqld is still there to be stopped.
    MysqldServer::installTestSignal(function ($process, int $signal): bool {
        $this->unkillable[(int) $process] = $process;

        return $signal === 28 ? throw new LogicException('interrupted') : false;
    });

    expect(fn () => WorkerRuntime::provision($this->tmp.'/run', $this->binaries, new CopyOnWriteCloner, $this->tmp.'/golden', tcp: true))
        ->toThrow(UnstoppableMysqld::class, "interrupted\n[warp] cannot stop mysqld (pid ")
        ->and(glob($this->tmp.'/run/w*'))->toBe([]);
});
