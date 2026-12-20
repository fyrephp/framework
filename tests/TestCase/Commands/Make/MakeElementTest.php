<?php
declare(strict_types=1);

namespace Tests\TestCase\Commands\Make;

use Fyre\Console\Command;
use Fyre\Console\CommandRunner;
use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Loader;
use Fyre\Core\Make;
use Fyre\DB\TypeParser;
use Fyre\Event\EventManager;
use Fyre\Utility\Inflector;
use Fyre\Utility\Path;
use Fyre\View\TemplateLocator;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\TestCase\Commands\ConsoleTestTrait;

use function file_put_contents;
use function mkdir;
use function rewind;
use function rmdir;
use function stream_get_contents;
use function unlink;

use const ROOT;

final class MakeElementTest extends TestCase
{
    use ConsoleTestTrait;

    protected CommandRunner $commandRunner;

    public function testMakeElement(): void
    {
        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('make:element', ['example'])
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;32mGenerated: tmp/templates/elements/example.php\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );

        rewind($this->error);

        $this->assertSame('', stream_get_contents($this->error));

        $filePath = 'tmp/templates/elements/example.php';

        $this->assertFileExists($filePath);

        $this->assertFileMatchesFormat(
            Make::loadStub('element'),
            $filePath
        );
    }

    public function testMakeElementExistingFile(): void
    {
        $filePath = 'tmp/templates/elements/example.php';
        @mkdir('tmp/templates/elements', 0755, true);
        file_put_contents($filePath, 'changed');

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('make:element', ['example'])
        );

        rewind($this->output);

        $this->assertSame('', stream_get_contents($this->output));

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mElement file already exists.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );

        $this->assertStringEqualsFile($filePath, 'changed');
    }

    public function testMakeElementForce(): void
    {
        $filePath = 'tmp/templates/elements/example.php';
        @mkdir('tmp/templates/elements', 0755, true);
        file_put_contents($filePath, 'changed');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('make:element', [
                'example',
                'force' => true,
            ])
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;32mGenerated: ".$filePath."\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );

        rewind($this->error);

        $this->assertSame('', stream_get_contents($this->error));

        $this->assertFileMatchesFormat(
            Make::loadStub('element'),
            $filePath
        );
    }

    public function testMakeElementInvalidPath(): void
    {
        file_put_contents('tmp/invalid', 'invalid');

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('make:element', [
                'example',
                'path' => 'tmp/invalid',
            ])
        );

        rewind($this->output);

        $this->assertSame('', stream_get_contents($this->output));

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mInvalid element path.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );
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
        $container->singleton(TemplateLocator::class);

        $tmpDir = Path::join(ROOT, 'tmp');

        $container->use(Loader::class)->addNamespaces([
            'Fyre\Commands\\' => Path::join(ROOT, 'src/Commands'),
        ]);
        $container->use(TemplateLocator::class)->addPath(Path::join($tmpDir, 'templates'));

        $this->setUpConsole($container);

        $this->commandRunner = $container->use(CommandRunner::class);
        $this->commandRunner->addNamespace('Fyre\Commands');

        @mkdir('tmp');
    }

    #[Override]
    protected function tearDown(): void
    {
        @unlink('tmp/invalid');
        @unlink('tmp/templates/elements/example.php');
        @rmdir('tmp/templates/elements');
        @rmdir('tmp/templates');
        @rmdir('tmp');
    }
}
