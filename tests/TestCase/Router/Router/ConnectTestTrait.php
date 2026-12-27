<?php
declare(strict_types=1);

namespace Tests\TestCase\Router\Router;

use Fyre\Core\Container;
use Fyre\Http\ClientResponse;
use Fyre\Http\ServerRequest;
use Fyre\Router\Router;
use Fyre\Router\Routes\ControllerRoute;
use Tests\Mock\Controllers\HomeController;

trait ConnectTestTrait
{
    public function testConnectContainerBinding(): void
    {
        $router = $this->container->use(Router::class);
        $response = $this->container->build(ClientResponse::class);

        $container = new Container();
        $container->instance(ClientResponse::class, $response);
        $this->container->instance(Container::class, $container);

        $route = $router->connect('/', static fn(ClientResponse $response): ClientResponse => $response);
        $request = $this->container->build(ServerRequest::class) |> $router->parseRequest(...);

        $this->assertSame(
            $response,
            $route->handle($request)
        );
    }

    public function testConnectLeadingSlash(): void
    {
        $router = $this->container->use(Router::class);

        $router->connect('/home', HomeController::class);

        $request = $this->container->build(ServerRequest::class, [
            'options' => [
                'uri' => '/home',
            ],
        ]);

        $route = $router->parseRequest($request)->getAttribute('route');

        $this->assertInstanceOf(
            ControllerRoute::class,
            $route
        );

        $this->assertSame(
            HomeController::class,
            $route->getController()
        );
    }

    public function testConnectTrailingSlash(): void
    {
        $router = $this->container->use(Router::class);

        $router->connect('home/', HomeController::class);

        $request = $this->container->build(ServerRequest::class, [
            'options' => [
                'uri' => '/home',
            ],
        ]);

        $route = $router->parseRequest($request)->getAttribute('route');

        $this->assertInstanceOf(
            ControllerRoute::class,
            $route
        );

        $this->assertSame(
            HomeController::class,
            $route->getController()
        );
    }
}
