<?php
declare(strict_types=1);

namespace Tests\TestCase\Commands;

use Fyre\Console\Command;
use Fyre\Console\CommandRunner;
use Fyre\Console\Console;
use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Loader;
use Fyre\DB\TypeParser;
use Fyre\Event\EventManager;
use Fyre\Router\Router;
use Fyre\Utility\Inflector;
use Fyre\Utility\Path;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Mock\Controllers\HomeController;

use function fclose;
use function fopen;
use function rewind;
use function stream_get_contents;

use const ROOT;

final class RouteCommandTest extends TestCase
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

    protected Router $router;

    public function testList(): void
    {
        $this->router->group(static function(Router $router): void {
            $router->get(
                'items/{id}',
                [HomeController::class, 'show'],
                middleware: ['bindings'],
                as: 'show',
                signed: true
            );
        }, prefix: 'api', middleware: ['auth'], as: 'api.');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('route:list')
        );

        rewind($this->output);
        $output = stream_get_contents($this->output);

        $this->assertIsString($output);

        $this->assertStringContainsString('/api/items/{id}', $output);
        $this->assertStringContainsString('api.show', $output);
        $this->assertStringContainsString('HomeController::show', $output);
        $this->assertStringContainsString('auth, bindings', $output);

        $this->assertStringContainsString('Signed', $output);
        $this->assertStringContainsString('Yes', $output);
    }

    public function testListDiscoveredRoutes(): void
    {
        $this->router->discoverRoutes(['Tests\Mock\Controllers\Locate']);

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('route:list')
        );

        rewind($this->output);
        $output = stream_get_contents($this->output);

        $this->assertIsString($output);

        $this->assertStringContainsString('comments.get', $output);
        $this->assertStringContainsString('comments.delete', $output);
        $this->assertStringContainsString('DELETE', $output);
    }

    public function testListEmpty(): void
    {
        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('route:list')
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;34mNo routes found.\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );
    }

    public function testListRedirect(): void
    {
        $this->router->redirect('legacy', '/new');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('route:list')
        );

        rewind($this->output);
        $output = stream_get_contents($this->output);

        $this->assertIsString($output);

        $this->assertStringContainsString('/legacy', $output);
        $this->assertStringContainsString('Redirect to /new', $output);

        $this->assertStringContainsString(
            'CONNECT|DELETE|GET|HEAD|OPTIONS|PATCH|POST|PUT|TRACE',
            $output
        );
    }

    public function testMatchDiscoveredRoute(): void
    {
        $this->router->discoverRoutes(['Tests\Mock\Controllers\Locate']);

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('route:match', ['get', '/app/comments/get/42?preview=1'])
        );

        rewind($this->output);
        $output = stream_get_contents($this->output);

        $this->assertIsString($output);

        $this->assertStringContainsString('comments.get', $output);
        $this->assertStringContainsString('CommentsController::get', $output);
        $this->assertStringNotContainsString('comments.delete', $output);
    }

    public function testMatchDoesNotDispatch(): void
    {
        $this->router->get(
            'items/{id}',
            function(): void {
                $this->fail('The route was dispatched.');
            },
            host: 'example.com',
            middleware: ['unregistered'],
            as: 'items.show',
            signed: true
        );

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('route:match', ['HEAD', 'https://example.com/app/items/1'])
        );

        rewind($this->output);
        $output = stream_get_contents($this->output);

        $this->assertIsString($output);

        $this->assertStringContainsString('items.show', $output);
        $this->assertStringContainsString('Closure', $output);
        $this->assertStringContainsString('unregistered', $output);
        $this->assertStringContainsString('Yes', $output);
    }

    public function testMatchMethodNotAllowed(): void
    {
        $this->router->get('items', HomeController::class);

        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('route:match', ['POST', '/items'])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mMethod not allowed. Allowed methods: GET, HEAD.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );
    }

    public function testMatchNotFound(): void
    {
        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->run('route:match', ['GET', '/missing'])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mNo route found for the path `/missing`.\033[0m".PHP_EOL,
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
        $container->singleton(Router::class);

        $container->use(Config::class)->set('App.baseUri', 'https://example.com/app');

        $this->router = $container->use(Router::class);

        $container->use(Loader::class)->addNamespaces([
            'Fyre\Commands\\' => Path::join(ROOT, 'src/Commands'),
            'Tests\\' => Path::join(ROOT, 'tests'),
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
    }

    #[Override]
    protected function tearDown(): void
    {
        fclose($this->input);
        fclose($this->output);
        fclose($this->error);
    }
}
