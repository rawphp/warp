<?php

declare(strict_types=1);

use RawPHP\Warp\Db\MysqlBinaries;
use RawPHP\Warp\Db\MysqldServer;
use RawPHP\Warp\Support\Dirs;

beforeEach(function () {
    if (! mysqldAvailable()) {
        $this->markTestSkipped('mysqld not found — install MySQL 8 or set WARP_DB_MYSQLD');
    }

    $this->tmp = sys_get_temp_dir().'/warp-srv-'.bin2hex(random_bytes(4));
    // /tmp keeps the socket under macOS's 104-byte sun_path cap.
    $this->socket = '/tmp/warp-t'.getmypid().'-'.bin2hex(random_bytes(3)).'.sock';
    $this->server = new MysqldServer(
        MysqlBinaries::discover(),
        $this->tmp.'/datadir',
        $this->socket,
        $this->tmp.'/error.log',
    );
});

afterEach(function () {
    if (isset($this->server)) {
        try {
            $this->server->stop();
        } catch (Throwable) {
        }
    }
    if (isset($this->tmp)) {
        Dirs::delete($this->tmp);
    }
    if (isset($this->socket)) {
        @unlink($this->socket);
    }
});

it('rejects socket paths longer than 100 chars at construction', function () {
    new MysqldServer(MysqlBinaries::discover(), '/tmp/d', '/tmp/'.str_repeat('x', 120).'.sock', '/tmp/e.log');
})->throws(RuntimeException::class, '[warp] socket path too long');

it('initializes, starts, serves a database, and shuts down cleanly enough to restart', function () {
    $this->server->initialize();
    $this->server->start();

    expect($this->server->running())->toBeTrue()
        ->and(file_exists($this->socket))->toBeTrue();

    $this->server->createDatabase('warp_it');

    // Clean shutdown is the golden-snapshot contract: a restart from the same
    // datadir must come up without crash recovery.
    $this->server->stop();

    expect($this->server->running())->toBeFalse();

    $this->server->start();

    expect($this->server->running())->toBeTrue()
        ->and(file_get_contents($this->tmp.'/error.log'))->not->toContain('Database was not shut down normally');
});

it('stop is a no-op when never started', function () {
    $this->server->stop();

    expect($this->server->running())->toBeFalse();
});

it('accepts far more simultaneous connections than the stock mysqld default', function () {
    $this->server->initialize();
    $this->server->start();

    // MySQL's compiled-in default max_connections is 151. Under warm-worker mode a
    // single worker process stays alive across a whole suite and accumulates
    // connections against its per-worker mysqld, exhausting that ceiling with
    // SQLSTATE[08004] [1040]. REQ-112 raises the limit; 200 held-open connections
    // clears the stock default (which would fail at ~152, one reserved SUPER slot
    // above 151) and proves it.
    $connections = [];

    try {
        for ($i = 0; $i < 200; $i++) {
            $connections[] = new PDO(
                'mysql:unix_socket='.$this->socket,
                'root',
                '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5],
            );
        }

        expect($connections)->toHaveCount(200);
    } finally {
        // Drop the handles before afterEach's stop() so it isn't racing 200 live threads.
        $connections = [];
    }
});

it('starts with memory caps sized for a throwaway worker, not production defaults', function () {
    $this->server->initialize();
    $this->server->start();

    $pdo = new PDO('mysql:unix_socket='.$this->socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $vars = $pdo->query(
        'SELECT @@table_open_cache AS table_open_cache, @@table_definition_cache AS table_definition_cache,'
        .' @@performance_schema AS performance_schema, @@innodb_buffer_pool_size AS innodb_buffer_pool_size,'
        .' @@innodb_log_buffer_size AS innodb_log_buffer_size, @@temptable_max_ram AS temptable_max_ram,'
        .' @@performance_schema_digests_size AS ps_digests,'
        .' @@performance_schema_events_statements_history_long_size AS ps_statements_long,'
        .' @@performance_schema_events_stages_history_long_size AS ps_stages_long,'
        .' @@performance_schema_events_waits_history_long_size AS ps_waits_long,'
        .' @@performance_schema_events_transactions_history_long_size AS ps_transactions_long',
    )->fetch(PDO::FETCH_ASSOC);

    expect((int) $vars['table_open_cache'])->toBe(200)
        ->and((int) $vars['table_definition_cache'])->toBe(400)
        ->and((int) $vars['performance_schema'])->toBe(1)
        ->and((int) $vars['innodb_buffer_pool_size'])->toBe(32 * 1024 * 1024)
        ->and((int) $vars['innodb_log_buffer_size'])->toBe(8 * 1024 * 1024)
        ->and((int) $vars['temptable_max_ram'])->toBe(64 * 1024 * 1024)
        ->and((int) $vars['ps_digests'])->toBe(1000)
        ->and((int) $vars['ps_statements_long'])->toBe(0)
        ->and((int) $vars['ps_stages_long'])->toBe(0)
        ->and((int) $vars['ps_waits_long'])->toBe(0)
        ->and((int) $vars['ps_transactions_long'])->toBe(0);
});

it('reports the row locks a transaction holds in performance_schema.data_locks', function () {
    $this->server->initialize();
    $this->server->start();
    $this->server->createDatabase('warp_locks');

    // Host tests read performance_schema (for example, they assert row locks
    // through performance_schema.data_locks), so a worker mysqld must keep it on.
    $pdo = new PDO(
        'mysql:unix_socket='.$this->socket.';dbname=warp_locks',
        'root',
        '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $pdo->exec('CREATE TABLE accounts (id INT PRIMARY KEY, balance INT NOT NULL) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO accounts (id, balance) VALUES (1, 10), (2, 20)');

    $pdo->beginTransaction();

    try {
        $pdo->exec('UPDATE accounts SET balance = balance + 1 WHERE id = 1');

        $locks = (int) $pdo->query(
            'SELECT COUNT(*) FROM performance_schema.data_locks WHERE engine_transaction_id ='
            .' (SELECT trx_id FROM information_schema.innodb_trx WHERE trx_mysql_thread_id = CONNECTION_ID())',
        )->fetchColumn();

        expect($locks)->toBeGreaterThan(0);
    } finally {
        $pdo->rollBack();
    }
});

it('holds under 400 MB with many trigger-heavy tables open across connections', function () {
    $this->server->initialize();
    $this->server->start();
    $this->server->createDatabase('warp_mem');

    $connect = fn (): PDO => new PDO(
        'mysql:unix_socket='.$this->socket.';dbname=warp_mem',
        'root',
        '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );

    // An overall RSS ceiling on the shape that grows a worker: many tables with
    // long audit triggers, each cached open table holding its own parsed copy
    // (sp_head::main_mem_root). 50 tables fit under either open-table cache size;
    // the table_open_cache bound itself is pinned by the read-back test above.
    $body = static function (string $tag): string {
        $statements = '';

        for ($i = 0; $i < 12; $i++) {
            $statements .= "SET @warp_{$tag}_{$i} = CONCAT_WS('|', NEW.id, NEW.payload, '"
                .str_repeat('audit-trail-padding-', 4)."{$i}');\n";
        }

        return "BEGIN\n{$statements}END";
    };

    $ddl = $connect();

    for ($t = 0; $t < 50; $t++) {
        $ddl->exec("CREATE TABLE t{$t} (id INT AUTO_INCREMENT PRIMARY KEY, payload VARCHAR(255) NOT NULL)");

        foreach (['bi' => 'BEFORE INSERT', 'ai' => 'AFTER INSERT', 'bu' => 'BEFORE UPDATE'] as $tag => $event) {
            $trigger = $body($tag);

            expect(strlen($trigger))->toBeGreaterThanOrEqual(1024);

            $ddl->exec("CREATE TRIGGER t{$t}_{$tag} {$event} ON t{$t} FOR EACH ROW {$trigger}");
        }
    }

    $ddl = null;

    // Fire every trigger from three connections so each table is opened (and its
    // triggers parsed) more than once.
    $connections = [$connect(), $connect(), $connect()];

    foreach ($connections as $pdo) {
        for ($t = 0; $t < 50; $t++) {
            $pdo->exec("INSERT INTO t{$t} (payload) VALUES ('row')");
            $pdo->exec("UPDATE t{$t} SET payload = 'touched'");
        }
    }

    // Measure RSS, not sys.memory_*: the ceiling covers the whole process,
    // performance_schema's own buffers (it stays on) included.
    $pid = (int) trim((string) file_get_contents($this->tmp.'/datadir/warp-mysqld.pid'));
    $rssKb = (int) trim((string) shell_exec('ps -o rss= -p '.$pid));

    $connections = [];

    expect($pid)->toBeGreaterThan(0)
        ->and($rssKb)->toBeGreaterThan(0)
        ->and($rssKb)->toBeLessThan(400 * 1024);
});
