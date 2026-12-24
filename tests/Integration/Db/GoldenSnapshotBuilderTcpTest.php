<?php

declare(strict_types=1);

use RawPHP\Warp\Db\CopyOnWriteCloner;
use RawPHP\Warp\Db\GoldenSnapshotBuilder;
use RawPHP\Warp\Db\MysqlBinaries;
use RawPHP\Warp\Db\SnapshotStore;
use RawPHP\Warp\Db\WorkerRuntime;
use RawPHP\Warp\Support\Dirs;

/** TCP mode of the golden build, and of workers in processes of their own that clone it. */
beforeEach(function () {
    if (! mysqldAvailable()) {
        $this->markTestSkipped('mysqld not found — install MySQL 8 or set WARP_DB_MYSQLD');
    }
    if (! extension_loaded('pdo_mysql')) {
        $this->markTestSkipped('pdo_mysql not loaded');
    }

    $this->root = sys_get_temp_dir().'/warp-gold-tcp-'.bin2hex(random_bytes(4));
    $this->store = new SnapshotStore($this->root.'/snapshots');
    $this->builder = new GoldenSnapshotBuilder(MysqlBinaries::discover(), $this->store, tcp: true);
    $this->key = sha1('golden-tcp-'.bin2hex(random_bytes(4)));
    $this->seed = static function (string $socket, string $database, ?int $port = null): void {
        $pdo = new PDO("mysql:host=127.0.0.1;port={$port};dbname={$database}", 'root', '');
        $pdo->exec('CREATE TABLE marks (id INT PRIMARY KEY)');
        $pdo->exec('INSERT INTO marks VALUES (1)');
    };
});

afterEach(function () {
    if (isset($this->root)) {
        Dirs::delete($this->root);
    }
});

it('builds over a loopback port, promotes no temp dir, and gives parallel workers a port and data each', function () {
    $seen = null;
    $this->builder->build($this->key, 'warp_golden', function (string $socket, string $database, ?int $port = null) use (&$seen): void {
        $seen = [$socket, $port];
        ($this->seed)($socket, $database, $port);
    });

    expect($seen[0])->toBe('')
        ->and($seen[1])->toBeGreaterThan(0)
        ->and(is_dir($this->store->datadir($this->key).'/warp_golden'))->toBeTrue()
        ->and(is_dir($this->store->path($this->key).'/tmp'))->toBeFalse()
        ->and(glob($this->root.'/snapshots/*.staging-*'))->toBe([]);

    // Each process provisions, then waits until all are up before it writes and counts.
    $worker = <<<'PHP'
        require $argv[1];
        [, , $run, $golden, $id] = $argv;
        $worker = RawPHP\Warp\Db\WorkerRuntime::provision(
            $run, RawPHP\Warp\Db\MysqlBinaries::discover(), new RawPHP\Warp\Db\CopyOnWriteCloner, $golden, tcp: true,
        );
        try {
            touch("$run/up-$id");
            for ($i = 0; $i < 600 && count(glob("$run/up-*")) < 3; $i++) {
                usleep(100_000);
            }
            $pdo = new PDO("mysql:host=127.0.0.1;port={$worker->port()};dbname=warp_golden", "root", "");
            $pdo->exec("INSERT INTO marks VALUES (1$id)");
            echo json_encode([
                "port" => $worker->port(),
                "marks" => $pdo->query("SELECT id FROM marks ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
                "datadir" => $pdo->query("SELECT @@datadir")->fetchColumn(),
                "tmpdir" => $pdo->query("SELECT @@tmpdir")->fetchColumn(),
                "workerDir" => $worker->workerDir(),
            ]);
            unset($pdo);
        } finally {
            $worker->shutdown();
        }
        PHP;
    $run = $this->root.'/run';
    Dirs::ensure($run);
    $processes = [];
    foreach ([1, 2, 3] as $id) {
        $process = proc_open(
            [PHP_BINARY, '-r', $worker, '--', dirname(__DIR__, 3).'/vendor/autoload.php', $run, $this->store->datadir($this->key), (string) $id],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$this->root}/out-{$id}", 'w'], 2 => ['file', "{$this->root}/err-{$id}", 'w']],
            $pipes,
        );
        $processes[$id] = $process;
    }

    $ports = [];
    foreach ($processes as $id => $process) {
        expect(proc_close($process))->toBe(0, (string) file_get_contents("{$this->root}/err-{$id}"));
        $result = json_decode((string) file_get_contents("{$this->root}/out-{$id}"), true);
        $ports[] = $result['port'];

        expect(array_map(intval(...), $result['marks']))->toBe([1, 10 + $id])
            ->and(rtrim($result['datadir'], '/'))->toBe($result['workerDir'].'/datadir')
            ->and($result['tmpdir'])->toBe($result['workerDir'].'/tmp');
    }

    expect(array_unique($ports))->toHaveCount(3)
        ->and(glob($run.'/w*'))->toBe([]);
});

it('names DB_HOST and DB_PORT when the build migrated some other server', function () {
    expect(fn () => $this->builder->build($this->key, 'warp_golden', static function (): void {}))
        ->toThrow(RuntimeException::class, 'check DB_HOST/DB_PORT wiring');

    expect($this->store->exists($this->key))->toBeFalse()
        ->and(glob($this->root.'/snapshots/*.staging-*'))->toBe([]);
});
