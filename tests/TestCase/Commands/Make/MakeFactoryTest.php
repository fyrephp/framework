<?php
declare(strict_types=1);

namespace Tests\TestCase\Commands\Make;

use Fyre\Console\Command;
use Fyre\Console\CommandRunner;
use Fyre\Console\Console;
use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Loader;
use Fyre\Core\Make;
use Fyre\DB\TypeParser;
use Fyre\Event\EventManager;
use Fyre\ORM\EntityLocator;
use Fyre\ORM\Factory;
use Fyre\Utility\Inflector;
use Fyre\Utility\Path;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Mock\Entities\Post;

use function fclose;
use function file_put_contents;
use function fopen;
use function implode;
use function is_subclass_of;
use function mkdir;
use function rewind;
use function rmdir;
use function stream_get_contents;
use function unlink;

use const ROOT;

final class MakeFactoryTest extends TestCase
{
    protected CommandRunner $commandRunner;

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

    public function testMakeFactory(): void
    {
        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('make:factory', ['Posts'])
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;32mGenerated: tmp/Factories/PostsFactory.php\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );

        rewind($this->error);

        $this->assertSame('', stream_get_contents($this->error));

        $filePath = Path::join(ROOT, 'tmp/Factories/PostsFactory.php');

        $this->assertFileExists($filePath);

        $this->assertFileMatchesFormat(
            Make::loadStub('factory', [
                '{namespace}' => 'App\Factories',
                '{uses}' => implode(PHP_EOL, [
                    'use Fyre\ORM\Factory;',
                    'use Override;',
                    'use Tests\Mock\Entities\Post;',
                ]),
                '{entityClass}' => 'Post',
                '{class}' => 'PostsFactory',
            ]),
            $filePath
        );

        require $filePath;

        $this->assertTrue(
            is_subclass_of('App\Factories\PostsFactory', Factory::class)
        );
    }

    public function testMakeFactoryExistingFile(): void
    {
        $filePath = 'tmp/ItemsFactory.php';
        file_put_contents($filePath, 'changed');

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('make:factory', [
                'Items',
                'namespace' => 'App',
            ])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mFactory file already exists.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );

        rewind($this->output);

        $this->assertSame('', stream_get_contents($this->output));

        $this->assertStringEqualsFile($filePath, 'changed');
    }

    public function testMakeFactoryForce(): void
    {
        $filePath = 'tmp/ItemsFactory.php';
        file_put_contents($filePath, 'changed');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('make:factory', [
                'Items',
                'namespace' => 'App',
                'force' => true,
            ])
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;32mGenerated: tmp/ItemsFactory.php\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );

        rewind($this->error);

        $this->assertSame('', stream_get_contents($this->error));

        $this->assertFileMatchesFormat(
            Make::loadStub('factory', [
                '{namespace}' => 'App',
                '{uses}' => implode(PHP_EOL, [
                    'use Fyre\ORM\Entity;',
                    'use Fyre\ORM\Factory;',
                    'use Override;',
                ]),
                '{entityClass}' => 'Entity',
                '{class}' => 'ItemsFactory',
            ]),
            $filePath
        );
    }

    public function testMakeFactoryNamespaceNotFound(): void
    {
        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('make:factory', [
                'Items',
                'namespace' => 'Missing',
            ])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mNamespace path not found.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );

        rewind($this->output);

        $this->assertSame('', stream_get_contents($this->output));
    }

    #[Override]
    protected function setUp(): void
    {
        $container = new Container();
        $container->singleton(Loader::class);
        $container->singleton(Inflector::class);
        $container->singleton(Config::class);
        $container->singleton(EventManager::class);
        $container->singleton(TypeParser::class);
        $container->singleton(CommandRunner::class);
        $container->singleton(Make::class);
        $container->singleton(EntityLocator::class);

        $container->use(EntityLocator::class)->map('Posts', Post::class);

        $tmpDir = Path::join(ROOT, 'tmp');

        $container->use(Loader::class)->addNamespaces([
            'App\\' => $tmpDir,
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

        $container->instance(Console::class, new Console($input, $output, $error));

        $this->commandRunner = $container->use(CommandRunner::class);
        $this->commandRunner->addNamespace('Fyre\Commands');

        @mkdir('tmp');
    }

    #[Override]
    protected function tearDown(): void
    {
        @unlink('tmp/Factories/PostsFactory.php');
        @unlink('tmp/ItemsFactory.php');
        @rmdir('tmp/Factories');
        @rmdir('tmp');

        fclose($this->input);
        fclose($this->output);
        fclose($this->error);
    }
}
