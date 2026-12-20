<?php
declare(strict_types=1);

namespace Fyre\Commands\Traits;

use Closure;
use Fyre\Console\Command;
use Fyre\Router\Route;
use Fyre\Router\Routes\ControllerRoute;
use Psr\Http\Server\MiddlewareInterface;

use function array_map;
use function implode;
use function is_string;

/**
 * Displays registered routes without resolving middleware or controllers.
 *
 * @internal
 *
 * @phpstan-require-extends Command
 */
trait RouteTableTrait
{
    /**
     * Displays a route table.
     *
     * @param Route[] $routes The routes.
     */
    protected function displayRoutes(array $routes): void
    {
        $data = [];

        foreach ($routes as $route) {
            $methods = $this->router->getRouteMethods($route) |> implode('|', ?);

            $destination = $route->getDestination();
            $target = match (true) {
                $route instanceof ControllerRoute => $route->getController().'::'.$route->getAction(),
                $destination instanceof Closure => 'Closure',
                is_string($destination) => 'Redirect to '.$destination,
                default => implode('::', $destination),
            };

            $middleware = $route->getMiddleware()
                |> array_map(
                    static fn(Closure|MiddlewareInterface|string $item): string => is_string($item) ?
                        $item :
                        $item::class,
                    ?
                )
                |> implode(', ', ?);

            $data[] = [
                $methods,
                $route->getPath(),
                $this->router->getRouteAlias($route) ?? '-',
                $target,
                $middleware ?: '-',
                $route->isSigned() ? 'Yes' : 'No',
            ];
        }

        $this->io->table($data, ['Methods', 'Path', 'Alias', 'Destination', 'Middleware', 'Signed']);
    }
}
