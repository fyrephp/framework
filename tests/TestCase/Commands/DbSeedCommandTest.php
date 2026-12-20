<?php
declare(strict_types=1);

namespace Tests\TestCase\Commands;

use Fyre\Console\Command;
use Fyre\Console\CommandRunner;
use Fyre\Console\Console;
use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Loader;
use Fyre\DB\Seed\SeederRunner;
use Fyre\DB\TypeParser;
use Fyre\Event\EventManager;
use Fyre\ORM\ModelRegistry;
use Fyre\Utility\Inflector;
use Fyre\Utility\Path;
use Override;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function fclose;
use function fopen;
use function rewind;
use function stream_get_contents;

use const ROOT;

final class DbSeedCommandTest extends TestCase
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

    public function testDbSeed(): void
    {
        $runner = $this->createMock(SeederRunner::class);
        $runner->expects($this->once())
            ->method('run')
            ->with('Examples.Demo');

        $this->container->instance(SeederRunner::class, $runner);

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('db:seed', ['Examples.Demo'])
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;32mSeeded: Examples.Demo\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );

        rewind($this->error);

        $this->assertSame('', stream_get_contents($this->error));
    }

    public function testDbSeedMissingSeeder(): void
    {
        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('db:seed', ['Missing'])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mSeeder `Missing` does not exist.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );

        rewind($this->output);

        $this->assertSame('', stream_get_contents($this->output));
    }

    public function testDbSeedNestedFailure(): void
    {
        $models = $this->createStub(ModelRegistry::class);
        $models->method('use')
            ->willThrowException(new RuntimeException('Users unavailable.'));

        $this->container->instance(ModelRegistry::class, $models);

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('db:seed', ['Database'])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mSeeder `Tests\\Mock\\Seeders\\DatabaseSeeder` failed: Seeder `Tests\\Mock\\Seeders\\DemoSeeder` failed: Users unavailable.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );

        rewind($this->output);

        $this->assertSame('', stream_get_contents($this->output));
    }

    public function testDbSeedRecursiveSeeder(): void
    {
        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('db:seed', ['Recursive'])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mSeeder `Tests\\Mock\\Seeders\\RecursiveSeeder` failed: Seeder `Tests\\Mock\\Seeders\\RecursiveSeeder` is already running.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );

        rewind($this->output);

        $this->assertSame('', stream_get_contents($this->output));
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
        $this->container->singleton(CommandRunner::class);
        $this->container->singleton(SeederRunner::class);

        $this->container->use(SeederRunner::class)->addNamespace('Tests\Mock\Seeders');

        $this->container->use(Loader::class)->addNamespaces([
            'Fyre\Commands\\' => Path::join(ROOT, 'src/Commands'),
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
        fclose($this->input);
        fclose($this->output);
        fclose($this->error);
    }
}
