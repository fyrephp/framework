<?php
declare(strict_types=1);

namespace Tests\TestCase\Queue\Postgres;

use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\DB\ConnectionManager;
use Fyre\DB\Handlers\Postgres\PostgresConnection;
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
            'className' => PostgresConnection::class,
            'host' => getenv('POSTGRES_HOST'),
            'username' => getenv('POSTGRES_USERNAME'),
            'password' => getenv('POSTGRES_PASSWORD'),
            'database' => getenv('POSTGRES_DATABASE'),
            'port' => getenv('POSTGRES_PORT'),
            'persist' => false,
        ];

        $container->use(Config::class)->set('Database', [
            'default' => $connection,
            'other' => $connection,
        ]);

        return $container;
    }
}
