<?php
declare(strict_types=1);

namespace Tests\TestCase\Queue\MariaDb;

use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\DB\ConnectionManager;
use Fyre\DB\Handlers\Mysql\MysqlConnection;
use Fyre\DB\TypeParser;
use Fyre\Queue\QueueManager;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\TestCase\Queue\Shared\DatabaseQueueTestTrait;

use function getenv;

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
            'className' => MysqlConnection::class,
            'host' => getenv('MARIADB_HOST'),
            'username' => getenv('MARIADB_USERNAME'),
            'password' => getenv('MARIADB_PASSWORD'),
            'database' => getenv('MARIADB_DATABASE'),
            'port' => getenv('MARIADB_PORT'),
            'persist' => false,
        ];

        $container->use(Config::class)->set('Database', [
            'default' => $connection,
            'other' => $connection,
        ]);

        return $container;
    }
}
