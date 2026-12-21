<?php

declare(strict_types=1);

use RawPHP\Warp\Db\MysqlBinaries;
use RawPHP\Warp\Db\MysqldServer;

function unitMysqldServer(): MysqldServer
{
    return new MysqldServer(
        new MysqlBinaries('/usr/bin/mysqld', '/usr/bin/mysqladmin'),
        '/tmp/warp-unit/datadir',
        '/tmp/warp-unit.sock',
        '/tmp/warp-unit/error.log',
    );
}

it('starts the worker mysqld with native AIO off', function () {
    $flags = (fn () => $this->flags())->call(unitMysqldServer());

    expect($flags)->toContain('--innodb-use-native-aio=OFF');
});

it('initializes the golden datadir with native AIO off', function () {
    $flags = (fn () => $this->initializeFlags())->call(unitMysqldServer());

    expect($flags)
        ->toContain('--initialize-insecure')
        ->toContain('--innodb-use-native-aio=OFF');
});

it('starts the worker mysqld with performance_schema on and its buffers trimmed', function () {
    $flags = (fn () => $this->flags())->call(unitMysqldServer());

    expect($flags)
        ->not->toContain('--performance_schema=OFF')
        ->toContain('--performance_schema_digests_size=1000')
        ->toContain('--performance_schema_events_statements_history_long_size=0')
        ->toContain('--performance_schema_events_stages_history_long_size=0')
        ->toContain('--performance_schema_events_waits_history_long_size=0')
        ->toContain('--performance_schema_events_transactions_history_long_size=0');
});
