<?php
declare(strict_types=1);

namespace Tests\TestCase\Queue\Sqlite;

use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\DB\ConnectionManager;
use Fyre\DB\Handlers\Sqlite\SqliteConnection;
use Fyre\DB\TypeParser;
use Fyre\Queue\QueueManager;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\TestCase\Queue\Shared\DatabaseQueueTestTrait;

final class DatabaseQueueTest extends TestCase
{
    use DatabaseQueueTestTrait;

    #[Override]
    protected static function buildContainer(): Container
    {
        $container = new Container();
        $container->singleton(Config::class);
        $container->singleton(ConnectionManager::class);
        $container->singleton(QueueManager::class);
        $container->singleton(TypeParser::class);

        $connection = [
            'className' => SqliteConnection::class,
            'database' => 'queue_tests',
            'mode' => 'memory',
            'cache' => 'shared',
        ];

        $container->use(Config::class)->set('Database', [
            'default' => $connection,
            'other' => $connection,
        ]);

        return $container;
    }
}
