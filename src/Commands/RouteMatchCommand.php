<?php
declare(strict_types=1);

namespace Fyre\Commands;

use Fyre\Commands\Traits\RouteTableTrait;
use Fyre\Console\Command;
use Fyre\Console\Console;
use Fyre\Http\Exceptions\MethodNotAllowedException;
use Fyre\Http\Exceptions\NotFoundException;
use Fyre\Http\Factories\ServerRequestFactory;
use Fyre\Router\Route;
use Fyre\Router\Router;
use InvalidArgumentException;
use Override;
use Uri\InvalidUriException;

use function assert;
use function sprintf;

/**
 * Matches a request without dispatching the route.
 */
class RouteMatchCommand extends Command
{
    use RouteTableTrait;

    #[Override]
    protected readonly string|null $alias = 'route:match';

    #[Override]
    protected readonly string $description = 'Match an HTTP method and URL to a registered route.';

    #[Override]
    protected readonly array $options = [
        'method' => [
            'help' => 'HTTP method to match.',
            'text' => 'Please enter an HTTP method',
            'required' => true,
        ],
        'url' => [
            'help' => 'Path or absolute URL to match.',
            'text' => 'Please enter a URL',
            'required' => true,
        ],
    ];

    /**
     * {@inheritDoc}
     *
     * @param Console $io The Console.
     * @param Router $router The Router.
     * @param ServerRequestFactory $requestFactory The ServerRequestFactory.
     */
    public function __construct(
        Console $io,
        protected Router $router,
        protected ServerRequestFactory $requestFactory
    ) {
        parent::__construct($io);
    }

    /**
     * Runs the command.
     *
     * @param string $method The HTTP method.
     * @param string $url The request URL.
     * @return int|null The exit code.
     */
    public function run(string $method, string $url): int|null
    {
        try {
            $request = $this->requestFactory->createServerRequest($method, $url)
                |> $this->router->matchRequest(...);
        } catch (MethodNotAllowedException $e) {
            sprintf(
                'Method not allowed. Allowed methods: %s.',
                $e->getHeaders()['Allow']
            ) |> $this->io->error(...);

            return static::CODE_ERROR;
        } catch (InvalidArgumentException|InvalidUriException|NotFoundException $e) {
            $e->getMessage() |> $this->io->error(...);

            return static::CODE_ERROR;
        }

        $route = $request->getAttribute('route');

        assert($route instanceof Route);

        $this->displayRoutes([$route]);

        return static::CODE_SUCCESS;
    }
}
