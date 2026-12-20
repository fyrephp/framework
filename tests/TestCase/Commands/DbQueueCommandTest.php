<?php
declare(strict_types=1);

namespace Tests\TestCase\Commands;

use Fyre\Console\Command;
use Fyre\Console\CommandRunner;
use Fyre\Console\Console;
use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Loader;
use Fyre\DB\ConnectionManager;
use Fyre\DB\Forge\ForgeRegistry;
use Fyre\DB\Handlers\Sqlite\SqliteConnection;
use Fyre\DB\Schema\SchemaRegistry;
use Fyre\DB\TypeParser;
use Fyre\Event\EventManager;
use Fyre\Queue\Handlers\DatabaseQueue;
use Fyre\Queue\Message;
use Fyre\Queue\QueueManager;
use Fyre\Utility\Inflector;
use Fyre\Utility\Path;
use Override;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\Mock\Jobs\MockJob;

use function array_key_first;
use function fclose;
use function fopen;
use function rewind;
use function stream_get_contents;

use const ROOT;

final class DbQueueCommandTest extends TestCase
{
    protected CommandRunner $commandRunner;

    protected Container $container;

    /**
     * @var resource
     */
    protected $error;

    /**
     * @var resource
     */
    protected $input;

    /**
     * @var resource
     */
    protected $output;

    public function testDbQueueSetup(): void
    {
        $this->commandRunner->run('db:queue:setup', ['db' => 'jobs']);

        $queues = $this->container->use(QueueManager::class);
        $queues->push(MockJob::class, ['test' => 1]);

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('db:queue:setup', ['db' => 'jobs'])
        );

        $this->assertSame(1, $queues->use()->stats()['queued']);

        rewind($this->output);

        $this->assertSame(
            "\033[0;32mDatabase queue storage initialized.\033[0m".PHP_EOL.
            "\033[0;34mDatabase queue storage is already initialized.\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );
    }

    public function testQueueRetry(): void
    {
        $this->commandRunner->run('db:queue:setup', ['db' => 'jobs']);

        $queues = $this->container->use(QueueManager::class);
        $queues->push(MockJob::class, [], ['retry' => false]);

        $queue = $queues->use();
        $message = $queue->pop();

        $this->assertInstanceOf(Message::class, $message);
        $this->assertFalse($queue->fail($message));

        $id = $queue->getFailed() |> array_key_first(...);

        $this->assertIsString($id);

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('queue:retry', [$id, 'force' => true])
        );

        $this->assertSame([], $queue->getFailed());
        $this->assertSame(1, $queue->stats()['queued']);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testQueueWorkerFailure(): void
    {
        $this->commandRunner->run('db:queue:setup', ['db' => 'jobs']);

        $queues = $this->container->use(QueueManager::class);
        $queues->push(MockJob::class, [], [
            'method' => 'error',
            'retry' => false,
        ]);

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('queue:worker', [
                'maxJobs' => 1,
                'maxRuntime' => 5,
            ])
        );

        $queue = $queues->use();
        $id = $queue->getFailed() |> array_key_first(...);

        $this->assertIsString($id);

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('queue:failed')
        );

        rewind($this->output);

        $output = stream_get_contents($this->output);

        $this->assertIsString($output);
        $this->assertStringContainsString($id, $output);
        $this->assertStringContainsString(MockJob::class.'::error', $output);
        $this->assertStringContainsString('RuntimeException', $output);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->container = new Container();
        $this->container->singleton(Loader::class);
        $this->container->singleton(Inflector::class);
        $this->container->singleton(Config::class);
        $this->container->singleton(EventManager::class);
        $this->container->singleton(TypeParser::class);
        $this->container->singleton(ConnectionManager::class);
        $this->container->singleton(ForgeRegistry::class);
        $this->container->singleton(SchemaRegistry::class);
        $this->container->singleton(QueueManager::class);

        $this->container->use(Loader::class)->addNamespaces([
            'Fyre\Commands\\' => Path::join(ROOT, 'src/Commands'),
        ]);

        $this->container->use(Config::class)
            ->set('Database', [
                'jobs' => [
                    'className' => SqliteConnection::class,
                ],
            ])
            ->set('Queue', [
                'default' => [
                    'className' => DatabaseQueue::class,
                    'connectionKey' => 'jobs',
                ],
            ]);

        $input = fopen('php://memory', 'r+b');
        $output = fopen('php://memory', 'r+b');
        $error = fopen('php://memory', 'r+b');

        $this->assertIsResource($input);
        $this->assertIsResource($output);
        $this->assertIsResource($error);

        $this->input = $input;
        $this->output = $output;
        $this->error = $error;

        $this->container->instance(Console::class, new Console($input, $output, $error));

        $this->commandRunner = $this->container->use(CommandRunner::class);
        $this->commandRunner->addNamespace('Fyre\Commands');
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->container->use(ConnectionManager::class)->use('jobs')->disconnect();

        fclose($this->input);
        fclose($this->output);
        fclose($this->error);
    }
}
