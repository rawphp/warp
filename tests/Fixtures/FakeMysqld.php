<?php

declare(strict_types=1);

namespace RawPHP\Warp\Tests\Fixtures;

use RawPHP\Warp\Db\MysqlBinaries;
use RawPHP\Warp\Support\Dirs;

/**
 * A "mysqld" for TCP mode that takes --port or reports it taken, in mysqld's own
 * words. It initializes at once, and is its own mysqladmin, which always succeeds.
 */
final class FakeMysqld
{
    /** @param  float  $sleep  holds back its bind, the way a real one runs InnoDB up first */
    public static function write(string $dir, float $sleep = 0.0): MysqlBinaries
    {
        Dirs::ensure($dir);
        $stub = $dir.'/mysqld';
        file_put_contents($stub, '#!'.PHP_BINARY."\n<?php\n".'$sleep = '.var_export($sleep, true).';'.<<<'PHP'

            foreach ($argv as $arg) {
                if ($arg === '--version') { exit("mysqld  Ver 8.4.0 for Linux\n"); }
                if ($arg === '--initialize-insecure' || $arg === 'create') { exit(0); }
                if (preg_match('/^--(port|log-error)=(.*)$/', $arg, $m)) { $opt[$m[1]] = $m[2]; }
            }
            // One line per server started, for tests that count them.
            file_put_contents(__DIR__.'/started', getmypid()."\n", FILE_APPEND);
            usleep((int) ($sleep * 1e6));
            $say = fn (string $line) => file_put_contents($opt['log-error'], $line."\n", FILE_APPEND);
            $server = @stream_socket_server('tcp://127.0.0.1:'.$opt['port']);
            if ($server === false) {
                $say("[ERROR] [MY-010262] [Server] Can't start server: Bind on TCP/IP port: Address already in use");
                $say('[ERROR] [MY-010257] [Server] Do you already have another mysqld server running on port: '.$opt['port'].' ?');
                exit(1);
            }
            $say("[System] [MY-010931] [Server] mysqld: ready for connections. Version: '8.4.0'  socket: ''  port: ".$opt['port'].'  MySQL.');
            while (true) { @stream_socket_accept($server, 1); }
            PHP);
        chmod($stub, 0755);
        @symlink($stub, $dir.'/mysqladmin'); // where MysqlBinaries::discover() looks first

        return new MysqlBinaries($stub, $stub);
    }
}
