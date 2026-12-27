<?php
declare(strict_types=1);

namespace Tests\TestCase\Commands;

use Fyre\Cache\CacheManager;
use Fyre\Cache\Exceptions\CacheException;
use Fyre\Cache\Handlers\Array\ArrayCacher;
use Fyre\Console\Command;
use Fyre\Console\CommandRunner;
use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Loader;
use Fyre\DB\TypeParser;
use Fyre\Event\EventManager;
use Fyre\Utility\Inflector;
use Fyre\Utility\Path;
use Override;
use PHPUnit\Framework\TestCase;

use function rewind;
use function stream_get_contents;

use const ROOT;

final class CacheClearCommandTest extends TestCase
{
    use ConsoleTestTrait;

    protected CommandRunner $commandRunner;

    protected Container $container;

    public function testClear(): void
    {
        $manager = $this->container->use(CacheManager::class);
        $manager->setConfig('default', ['className' => ArrayCacher::class]);
        $manager->setConfig('other', ['className' => ArrayCacher::class]);

        $default = $manager->use();
        $other = $manager->use('other');

        $default->set('key', 'keep');
        $other->set('key', 'remove');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('cache:clear', ['config' => 'other'])
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;32mCache entries cleared.\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );

        $this->assertSame(
            'keep',
            $default->get('key')
        );

        $this->assertFalse(
            $other->has('key')
        );

        $this->assertTrue(
            $manager->hasConfig('other')
        );

        $this->assertSame(
            $other,
            $manager->use('other')
        );
    }

    public function testClearDisabled(): void
    {
        $manager = $this->container->use(CacheManager::class);
        $manager->setConfig('default', ['className' => ArrayCacher::class]);
        $manager->disable();

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('cache:clear')
        );

        $this->assertFalse(
            $manager->isEnabled()
        );
    }

    public function testClearException(): void
    {
        $handler = $this->createMock(ArrayCacher::class);
        $handler->expects($this->once())
            ->method('clear')
            ->willThrowException(new CacheException('Clearing is restricted.'));

        $manager = $this->createStub(CacheManager::class);
        $manager->method('hasConfig')->willReturn(true);
        $manager->method('isEnabled')->willReturn(true);
        $manager->method('use')->willReturn($handler);

        $this->container->instance(CacheManager::class, $manager);

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('cache:clear')
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mClearing is restricted.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );
    }

    public function testClearFailure(): void
    {
        $handler = $this->createMock(ArrayCacher::class);
        $handler->expects($this->once())
            ->method('clear')
            ->willReturn(false);

        $manager = $this->createStub(CacheManager::class);
        $manager->method('hasConfig')->willReturn(true);
        $manager->method('isEnabled')->willReturn(true);
        $manager->method('use')->willReturn($handler);

        $this->container->instance(CacheManager::class, $manager);

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('cache:clear')
        );
    }

    public function testClearMissingConfig(): void
    {
        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('cache:clear', ['missing'])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mCache config `missing` does not exist.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );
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
        $this->container->singleton(CacheManager::class);

        $this->container->use(Loader::class)->addNamespaces([
            'Fyre\Commands\\' => Path::join(ROOT, 'src/Commands'),
        ]);

        $this->setUpConsole($this->container);

        $this->commandRunner = $this->container->use(CommandRunner::class);
        $this->commandRunner->addNamespace('Fyre\Commands');
    }
}
