<?php
declare(strict_types=1);

namespace Tests\TestCase\View\Helpers;

use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Http\Factories\ServerRequestFactory;
use Fyre\Http\ServerRequest;
use Fyre\Router\Router;
use Fyre\View\CellRegistry;
use Fyre\View\HelperRegistry;
use Fyre\View\TemplateLocator;
use Fyre\View\View;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Mock\Controllers\HomeController;

use function time;

final class UrlTest extends TestCase
{
    protected Container $container;

    protected Router $router;

    protected View $view;

    public function testCurrentSigned(): void
    {
        $this->router->get('home/{id}', HomeController::class, as: 'home', signed: 900);

        $expires = time() + 60;
        $url = $this->router->url('home', ['id' => 1, '?' => ['page' => 2]], full: true, expires: $expires);

        $request = $this->container->use(ServerRequestFactory::class)
            ->createServerRequest('GET', $url)
            |> $this->router->parseRequest(...);

        $view = $this->container->build(View::class, ['request' => $request]);

        $this->assertSame(
            $this->router->url('home', ['id' => 1, '?' => ['sort' => 'title']], full: true, expires: $expires),
            $view->Url->current(['sort' => 'title'])
        );
    }

    public function testLink(): void
    {
        $this->router->get('home', 'Home');

        $this->assertSame(
            '<a href="/home">Title</a>',
            $this->view->Url->link('Title', [
                'href' => '/home',
            ])
        );
    }

    public function testLinkAttributes(): void
    {
        $this->router->get('home', 'Home');

        $this->assertSame(
            '<a class="test" href="/home">Title</a>',
            $this->view->Url->link('Title', [
                'class' => 'test',
                'href' => '/home',
            ])
        );
    }

    public function testLinkEscape(): void
    {
        $this->router->get('home', 'Home');

        $this->assertSame(
            '<a href="/home">&lt;i&gt;Title&lt;/i&gt;</a>',
            $this->view->Url->link('<i>Title</i>', [
                'href' => '/home',
            ])
        );
    }

    public function testLinkNoEscape(): void
    {
        $this->router->get('home', 'Home');

        $this->assertSame(
            '<a href="/home"><i>Title</i></a>',
            $this->view->Url->link('<i>Title</i>', [
                'href' => '/home',
            ], false)
        );
    }

    public function testPath(): void
    {
        $this->assertSame(
            '/assets/test.txt',
            $this->view->Url->path('/assets/test.txt')
        );
    }

    public function testPathFull(): void
    {
        $this->assertSame(
            'https://test.com/assets/test.txt',
            $this->view->Url->path('/assets/test.txt', true)
        );
    }

    public function testTo(): void
    {
        $this->router->get('home', HomeController::class, as: 'home');

        $this->assertSame(
            '/home',
            $this->view->Url->to('home', full: false)
        );
    }

    public function testToArguments(): void
    {
        $this->router->get('home/{id}', HomeController::class, as: 'home');

        $this->assertSame(
            '/home/1',
            $this->view->Url->to('home', ['id' => 1], full: false)
        );
    }

    public function testToFull(): void
    {
        $this->router->get('home', HomeController::class, as: 'home');

        $this->assertSame(
            'https://test.com/home',
            $this->view->Url->to('home', full: true)
        );
    }

    public function testToSigned(): void
    {
        $this->router->get('home/{id}', HomeController::class, as: 'home', signed: true);

        $expires = time() + 300;

        $this->assertSame(
            $this->router->url('home', ['id' => 1], expires: $expires),
            $this->view->Url->to('home', ['id' => 1], expires: $expires)
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->container = new Container();
        $this->container->singleton(Config::class);
        $this->container->singleton(TemplateLocator::class);
        $this->container->singleton(HelperRegistry::class);
        $this->container->singleton(CellRegistry::class);
        $this->container->singleton(Router::class);

        $this->container->use(Config::class)
            ->set('App.baseUri', 'https://test.com/')
            ->set('Router.signingKey', 'test-key');

        $this->router = $this->container->use(Router::class);

        $request = $this->container->build(ServerRequest::class);

        $this->view = $this->container->build(View::class, ['request' => $request]);
    }
}
