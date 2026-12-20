<?php
declare(strict_types=1);

namespace Fyre\Commands;

use Fyre\Commands\Traits\RouteTableTrait;
use Fyre\Console\Command;
use Fyre\Console\Console;
use Fyre\Router\Router;
use Override;

/**
 * Lists the routes registered by the application.
 */
class RouteListCommand extends Command
{
    use RouteTableTrait;

    #[Override]
    protected readonly string|null $alias = 'route:list';

    #[Override]
    protected readonly string $description = 'List registered routes in matching order.';

    /**
     * {@inheritDoc}
     *
     * @param Console $io The Console.
     * @param Router $router The Router.
     */
    public function __construct(
        Console $io,
        protected Router $router
    ) {
        parent::__construct($io);
    }

    /**
     * Runs the command.
     *
     * @return int|null The exit code.
     */
    public function run(): int|null
    {
        $routes = $this->router->getRoutes();

        if ($routes === []) {
            $this->io->info('No routes found.');
        } else {
            $this->displayRoutes($routes);
        }

        return static::CODE_SUCCESS;
    }
}
