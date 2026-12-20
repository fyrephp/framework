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
use Fyre\DB\Seed\SeederRunner;
use Fyre\DB\TypeParser;
use Fyre\Event\EventManager;
use Fyre\Utility\Inflector;
use Fyre\Utility\Path;
use Override;
use PHPUnit\Framework\TestCase;

use function fclose;
use function file_put_contents;
use function fopen;
use function ftruncate;
use function mkdir;
use function rewind;
use function rmdir;
use function stream_get_contents;
use function unlink;

use const ROOT;

final class MakeSeederTest extends TestCase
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

    protected SeederRunner $seederRunner;

    public function testMakeSeeder(): void
    {
        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('make:seeder', ['Examples.Demo'])
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;32mGenerated: tmp/Seeders/Examples/DemoSeeder.php\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );

        rewind($this->error);

        $this->assertSame('', stream_get_contents($this->error));

        $filePath = Path::join(ROOT, 'tmp/Seeders/Examples/DemoSeeder.php');

        $this->assertFileExists($filePath);

        $this->assertFileMatchesFormat(
            Make::loadStub('seeder', [
                '{namespace}' => 'App\Seeders\Examples',
                '{class}' => 'DemoSeeder',
            ]),
            $filePath
        );

        require $filePath;

        rewind($this->output);
        ftruncate($this->output, 0);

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

    public function testMakeSeederExistingFile(): void
    {
        $filePath = 'tmp/DemoSeeder.php';
        file_put_contents($filePath, 'changed');

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('make:seeder', [
                'Demo',
                'namespace' => 'App',
            ])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mSeeder file already exists.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );

        rewind($this->output);

        $this->assertSame('', stream_get_contents($this->output));

        $this->assertStringEqualsFile($filePath, 'changed');
    }

    public function testMakeSeederForce(): void
    {
        $filePath = 'tmp/DemoSeeder.php';
        file_put_contents($filePath, 'changed');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('make:seeder', [
                'Demo',
                'namespace' => 'App',
                'force' => true,
            ])
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;32mGenerated: tmp/DemoSeeder.php\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );

        rewind($this->error);

        $this->assertSame('', stream_get_contents($this->error));

        $this->assertFileMatchesFormat(
            Make::loadStub('seeder', [
                '{namespace}' => 'App',
                '{class}' => 'DemoSeeder',
            ]),
            $filePath
        );
    }

    public function testMakeSeederNamespaceNotFound(): void
    {
        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('make:seeder', [
                'Demo',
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

    public function testMakeSeederRegisteredNamespace(): void
    {
        $this->seederRunner->clearNamespaces();
        $this->seederRunner->addNamespace('App\Custom');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('make:seeder', ['Example'])
        );

        $this->assertFileExists('tmp/Custom/ExampleSeeder.php');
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
        $container->singleton(SeederRunner::class);

        $this->seederRunner = $container->use(SeederRunner::class)
            ->addNamespace('App\Seeders');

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
        @unlink('tmp/Seeders/Examples/DemoSeeder.php');
        @unlink('tmp/Custom/ExampleSeeder.php');
        @unlink('tmp/DemoSeeder.php');
        @rmdir('tmp/Seeders/Examples');
        @rmdir('tmp/Seeders');
        @rmdir('tmp/Custom');
        @rmdir('tmp');

        fclose($this->input);
        fclose($this->output);
        fclose($this->error);
    }
}
