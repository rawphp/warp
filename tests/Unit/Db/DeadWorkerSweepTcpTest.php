<?php

declare(strict_types=1);

use RawPHP\Warp\Db\CopyOnWriteCloner;
use RawPHP\Warp\Db\DeadWorkerSweep;
use RawPHP\Warp\Db\MysqlBinaries;
use RawPHP\Warp\Db\WorkerOwnerLock;
use RawPHP\Warp\Db\WorkerRuntime;
use RawPHP\Warp\Support\Dirs;
use RawPHP\Warp\Support\ProcessProbe;

/**
 * Sandboxed commands share <app>/.warp/run but not a pid namespace, so a pid one
 * of them wrote names nothing, or an unrelated process, to another.
 */
beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/ws-'.bin2hex(random_bytes(3)); // short: sun_path cap

    /** A worker dir past the sweep's grace period. */
    $this->workerDir = function (int $owner): string {
        $dir = $this->tmp.'/w'.bin2hex(random_bytes(3));
        Dirs::ensure($dir);
        file_put_contents($dir.'/owner.pid', (string) $owner);

        return $dir;
    };
    $this->age = static fn (string $dir): bool => touch($dir, time() - 3600);
    $this->deadPid = 2 ** 22 + 1; // above the kernel's largest pid
});

afterEach(function () {
    Dirs::delete($this->tmp);
});

it('leaves a worker of another pid namespace alone while its lock is held', function () {
    $dir = ($this->workerDir)($this->deadPid);
    $lock = WorkerOwnerLock::hold($dir);
    file_put_contents($dir.'/owner.lock', 'pid:[1]');
    ($this->age)($dir);

    DeadWorkerSweep::run($this->tmp);
    expect(is_dir($dir))->toBeTrue();

    fclose($lock);
    DeadWorkerSweep::run($this->tmp);
    expect(is_dir($dir))->toBeFalse();
});

it('removes a worker whose lock is free, whoever has its pids now, and signals nobody', function () {
    $bystander = proc_open(['sleep', '947'], [], $pipes);
    $pid = proc_get_status($bystander)['pid'];

    try {
        $dir = ($this->workerDir)(getmypid());
        Dirs::ensure($dir.'/datadir');
        file_put_contents($dir.'/datadir/warp-mysqld.pid', (string) $pid);
        fclose(WorkerOwnerLock::hold($dir));
        ($this->age)($dir);

        DeadWorkerSweep::run($this->tmp);

        expect(is_dir($dir))->toBeFalse()
            ->and(proc_get_status($bystander)['running'])->toBeTrue();
    } finally {
        proc_terminate($bystander, 9);
        proc_close($bystander);
    }
});

it('still goes by pid for a held lock of its own namespace, and for a dir without one', function () {
    $orphaned = ($this->workerDir)($this->deadPid);
    $lock = WorkerOwnerLock::hold($orphaned); // as an orphaned mysqld that inherited it would
    $plainDead = ($this->workerDir)($this->deadPid);
    $plainAlive = ($this->workerDir)(getmypid());
    array_map($this->age, [$orphaned, $plainDead, $plainAlive]);

    DeadWorkerSweep::run($this->tmp);
    fclose($lock);

    expect(is_dir($orphaned))->toBeFalse()
        ->and(is_dir($plainDead))->toBeFalse()
        ->and(is_dir($plainAlive))->toBeTrue();
});

it('has a TCP worker hold its lock for as long as it lives, and a socket worker write none', function (bool $tcp) {
    $golden = $this->tmp.'/golden';
    Dirs::ensure($golden);
    file_put_contents($golden.'/ibdata1', 'golden');
    $stub = $this->tmp.'/mysqld';
    // Notes what the worker dir holds and whether the lock is taken, then dies as a failed start.
    $probe = '$f = @fopen($argv[1]."/owner.lock", "r"); echo $f ? (flock($f, LOCK_SH | LOCK_NB) ? "free" : "held") : "none";';
    file_put_contents($stub, sprintf(
        "#!/bin/sh\n%s -r %s -- %s/run/w* > %s/seen\nexit 1\n",
        escapeshellarg(PHP_BINARY),
        escapeshellarg($probe),
        $this->tmp,
        $this->tmp,
    ));
    chmod($stub, 0755);

    expect(fn () => WorkerRuntime::provision($this->tmp.'/run', new MysqlBinaries($stub, $stub), new CopyOnWriteCloner, $golden, tcp: $tcp))
        ->toThrow(RuntimeException::class, 'mysqld exited during startup');

    expect(file_get_contents($this->tmp.'/seen'))->toBe($tcp ? 'held' : 'none')
        ->and(glob($this->tmp.'/run/w*'))->toBe([]);
})->with(['TCP mode' => [true], 'socket mode' => [false]]);

it('keeps the lock held for as long as a child that inherited it runs', function () {
    $dir = ($this->workerDir)(getmypid());
    $lock = WorkerOwnerLock::hold($dir);
    $child = proc_open(['sleep', '948'], [], $pipes);

    try {
        fclose($lock); // as the kernel does for a worker that was killed

        expect(WorkerOwnerLock::ownerGone($dir))->not->toBeTrue();
    } finally {
        proc_terminate($child, 9);
        proc_close($child);
    }

    expect(WorkerOwnerLock::ownerGone($dir))->toBeTrue();
});

it('stops the mysqld of a killed worker before it deletes the files under it', function () {
    Dirs::ensure($this->tmp.'/golden');
    file_put_contents($this->tmp.'/golden/ibdata1', 'golden');
    file_put_contents($this->tmp.'/mysqld', '#!'.PHP_BINARY."\n<?php\n".<<<'PHP'
        foreach ($argv as $arg) {
            if (preg_match('/^--(port|log-error|pid-file)=(.*)$/', $arg, $m)) { $opt[$m[1]] = $m[2]; }
        }
        $server = stream_socket_server('tcp://127.0.0.1:'.$opt['port']);
        file_put_contents($opt['pid-file'], getmypid());
        file_put_contents($opt['log-error'], "mysqld: ready for connections. Version: '8.4.0'  socket: ''  port: ".$opt['port']."  MySQL.\n");
        while (true) { @stream_socket_accept($server, 1); }
        PHP);
    chmod($this->tmp.'/mysqld', 0755);
    $worker = proc_open([PHP_BINARY, '-r', <<<'PHP'
        [, $autoload, $tmp] = $argv;
        require $autoload;
        $worker = RawPHP\Warp\Db\WorkerRuntime::provision(
            $tmp.'/run', new RawPHP\Warp\Db\MysqlBinaries($tmp.'/mysqld', ''),
            new RawPHP\Warp\Db\CopyOnWriteCloner, $tmp.'/golden', tcp: true,
        );
        echo $worker->workerDir(), "\n";
        sleep(60);
        PHP, '--', dirname(__DIR__, 3).'/vendor/autoload.php', $this->tmp], [1 => ['pipe', 'w']], $pipes);
    $dir = trim((string) fgets($pipes[1]));
    proc_terminate($worker, 9);
    proc_close($worker);
    $mysqld = (int) @file_get_contents($dir.'/datadir/warp-mysqld.pid');

    try {
        expect($mysqld)->toBeGreaterThan(0)
            ->and(ProcessProbe::alive($mysqld))->toBeTrue();
        ($this->age)($dir);

        DeadWorkerSweep::run($this->tmp.'/run');

        expect(ProcessProbe::alive($mysqld))->toBeFalse()
            ->and(is_dir($dir))->toBeFalse();
    } finally {
        ProcessProbe::signal($mysqld, 9);
    }
});
