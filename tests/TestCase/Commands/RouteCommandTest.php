<?php
declare(strict_types=1);

namespace Tests\TestCase\Commands;

use Fyre\Console\Command;
use Fyre\Console\CommandRunner;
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

use function preg_replace;
use function rewind;
use function stream_get_contents;

use const ROOT;

final class RouteCommandTest extends TestCase
{
    use ConsoleTestTrait;

    protected CommandRunner $commandRunner;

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

        $this->assertSame(
            '+---------+-----------------+----------+---------------------------------------------+----------------+--------+'.PHP_EOL.
            '| Methods | Path            | Alias    | Destination                                 | Middleware     | Signed |'.PHP_EOL.
            '+---------+-----------------+----------+---------------------------------------------+----------------+--------+'.PHP_EOL.
            '| GET     | /api/items/{id} | api.show | Tests\Mock\Controllers\HomeController::show | auth, bindings | Yes    |'.PHP_EOL.
            '+---------+-----------------+----------+---------------------------------------------+----------------+--------+'.PHP_EOL,
            stream_get_contents($this->output)
        );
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

        $output = preg_replace('/ +/', ' ', $output) ?? '';

        $this->assertStringContainsString(
            '| GET | /comments/get/{comment} | comments.get | Tests\Mock\Controllers\Locate\CommentsController::get | - | No |',
            $output
        );

        $this->assertStringContainsString(
            '| DELETE | /comments/delete/{comment} | comments.delete | Tests\Mock\Controllers\Locate\CommentsController::delete | - | No |',
            $output
        );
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

        $this->assertSame(
            '+------------------------------------------------------+---------+-------+------------------+------------+--------+'.PHP_EOL.
            '| Methods                                              | Path    | Alias | Destination      | Middleware | Signed |'.PHP_EOL.
            '+------------------------------------------------------+---------+-------+------------------+------------+--------+'.PHP_EOL.
            '| CONNECT|DELETE|GET|HEAD|OPTIONS|PATCH|POST|PUT|TRACE | /legacy | -     | Redirect to /new | -          | No     |'.PHP_EOL.
            '+------------------------------------------------------+---------+-------+------------------+------------+--------+'.PHP_EOL,
            stream_get_contents($this->output)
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

        $this->assertSame(
            '+---------+-------------------------+--------------+-------------------------------------------------------+------------+--------+'.PHP_EOL.
            '| Methods | Path                    | Alias        | Destination                                           | Middleware | Signed |'.PHP_EOL.
            '+---------+-------------------------+--------------+-------------------------------------------------------+------------+--------+'.PHP_EOL.
            '| GET     | /comments/get/{comment} | comments.get | Tests\Mock\Controllers\Locate\CommentsController::get | -          | No     |'.PHP_EOL.
            '+---------+-------------------------+--------------+-------------------------------------------------------+------------+--------+'.PHP_EOL,
            stream_get_contents($this->output)
        );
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

        $this->assertSame(
            '+---------+-------------+------------+-------------+--------------+--------+'.PHP_EOL.
            '| Methods | Path        | Alias      | Destination | Middleware   | Signed |'.PHP_EOL.
            '+---------+-------------+------------+-------------+--------------+--------+'.PHP_EOL.
            '| GET     | /items/{id} | items.show | Closure     | unregistered | Yes    |'.PHP_EOL.
            '+---------+-------------+------------+-------------+--------------+--------+'.PHP_EOL,
            stream_get_contents($this->output)
        );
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

        $this->setUpConsole($container);

        $this->commandRunner = $container->use(CommandRunner::class);
        $this->commandRunner->addNamespace('Fyre\Commands');
    }
}
