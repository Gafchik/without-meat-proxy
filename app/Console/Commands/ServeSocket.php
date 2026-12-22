<?php

namespace App\Console\Commands;

use App\Nomeat\SocketServer;
use Illuminate\Console\Command;

class ServeSocket extends Command
{
    protected $signature = 'nomeat:socket';

    protected $description = 'Сокет, который слушают сессии Claude через Monitor';

    public function handle(SocketServer $server): int
    {
        $server->run();

        return self::SUCCESS;
    }
}
