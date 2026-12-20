<?php
declare(strict_types=1);

namespace Tests\TestCase\View\Helpers;

use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Engine;
use Fyre\Core\Loader;
use Fyre\DB\Pagination\CursorPage;
use Fyre\DB\Pagination\Page;
use Fyre\DB\Pagination\PageWithTotal;
use Fyre\Http\Factories\ServerRequestFactory;
use Fyre\Http\ServerRequest;
use Fyre\Router\Router;
use Fyre\View\View;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;

use function htmlspecialchars;
use function time;

final class PaginationTest extends TestCase
{
    protected View $view;

    public function testCursorLinks(): void
    {
        $page = $this->createStub(CursorPage::class);
        $page->method('previousCursor')->willReturn('before');
        $page->method('nextCursor')->willReturn('after');

        $this->assertSame(
            '<a href="/app/posts?tag=R%26D&amp;cursor=before" rel="prev">Previous</a>',
            $this->view->Pagination->previous($page)
        );

        $this->assertSame(
            '<a href="/app/posts?tag=R%26D&amp;cursor=after" rel="next">Next</a>',
            $this->view->Pagination->next($page)
        );

        $this->assertSame(
            '',
            $this->view->Pagination->numbers($page)
        );
    }

    public function testLinksAtBoundaries(): void
    {
        $page = $this->createStub(Page::class);
        $page->method('previousPage')->willReturn(null);
        $page->method('nextPage')->willReturn(null);

        $this->assertSame(
            '',
            $this->view->Pagination->previous($page)
        );

        $this->assertSame(
            '',
            $this->view->Pagination->next($page)
        );
    }

    public function testNumbers(): void
    {
        $page = $this->createStub(PageWithTotal::class);
        $page->method('currentPage')->willReturn(3);
        $page->method('totalPages')->willReturn(10);

        $this->assertSame(
            '<a href="/app/posts?tag=R%26D&amp;page=2">2</a> '.
                '<span aria-current="page">3</span> '.
                '<a href="/app/posts?tag=R%26D&amp;page=4">4</a>',
            $this->view->Pagination->numbers($page, 1)
        );
    }

    public function testNumbersInvalidRadius(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The page radius cannot be negative.');

        $page = $this->createStub(PageWithTotal::class);

        $this->view->Pagination->numbers($page, -1);
    }

    public function testPageLinks(): void
    {
        $page = $this->createStub(Page::class);
        $page->method('previousPage')->willReturn(2);
        $page->method('nextPage')->willReturn(4);

        $this->assertSame(
            '<a href="/app/posts?tag=R%26D&amp;page=2" rel="prev">&lt; Back</a>',
            $this->view->Pagination->previous($page, '< Back')
        );

        $this->assertSame(
            '<a href="/app/posts?tag=R%26D&amp;page=4" rel="next">Next</a>',
            $this->view->Pagination->next($page)
        );

        $this->assertSame(
            '',
            $this->view->Pagination->numbers($page)
        );
    }

    public function testSignedLinksPreserveExpiry(): void
    {
        $app = new Engine(new Loader());
        $app->use(Config::class)
            ->set('App.baseUri', 'https://example.com/app')
            ->set('Router.signingKey', 'test-key');

        $router = $app->use(Router::class);
        $router->get('reports/{id}', static fn(): string => '', as: 'reports', signed: 900);

        $expires = time() + 60;
        $url = static fn(array $query): string => $router->url('reports', [
            'id' => 42,
            '?' => ['tag' => 'R&D', ...$query],
        ], full: true, expires: $expires);

        $request = $app->use(ServerRequestFactory::class)
            ->createServerRequest('GET', $url(['page' => 2]))
            |> $router->parseRequest(...);

        $view = $app->build(View::class, ['request' => $request]);

        $page = $this->createStub(PageWithTotal::class);
        $page->method('currentPage')->willReturn(2);
        $page->method('totalPages')->willReturn(3);

        $first = $url(['page' => 1]) |> htmlspecialchars(...);
        $last = $url(['page' => 3]) |> htmlspecialchars(...);

        $this->assertSame(
            '<a href="'.$first.'">1</a> '.
                '<span aria-current="page">2</span> '.
                '<a href="'.$last.'">3</a>',
            $view->Pagination->numbers($page)
        );

        $cursor = $this->createStub(CursorPage::class);
        $cursor->method('previousCursor')->willReturn('before');

        $previous = $url(['cursor' => 'before']) |> htmlspecialchars(...);

        $this->assertSame(
            '<a href="'.$previous.'" rel="prev">Previous</a>',
            $view->Pagination->previous($cursor)
        );

        $sort = $url(['sort' => 'name', 'direction' => 'asc']) |> htmlspecialchars(...);

        $this->assertSame(
            '<a href="'.$sort.'">name</a>',
            $view->Pagination->sort('name')
        );
    }

    public function testSortResetsPagination(): void
    {
        $this->assertSame(
            '<a href="/app/posts?tag=R%26D&amp;sort=title&amp;direction=asc">&lt;Title&gt;</a>',
            $this->view->Pagination->sort('title', '<Title>')
        );
    }

    public function testSortTogglesCurrentField(): void
    {
        $request = $this->view->getRequest()->withQueryParams([
            'filter' => ['published' => 'yes'],
            'sort' => 'title',
            'direction' => 'asc',
            'cursor' => 'after',
        ]);

        $view = new Container()->build(View::class, ['request' => $request]);

        $this->assertSame(
            '<a href="/app/posts?filter%5Bpublished%5D=yes&amp;sort=title&amp;direction=desc">Title</a>',
            $view->Pagination->sort('title', 'Title')
        );

        $this->assertSame(
            '<a href="/app/posts?filter%5Bpublished%5D=yes&amp;sort=id&amp;direction=asc">ID</a>',
            $view->Pagination->sort('id', 'ID')
        );
    }

    public function testTotalLinks(): void
    {
        $page = $this->createStub(PageWithTotal::class);
        $page->method('previousPage')->willReturn(2);
        $page->method('nextPage')->willReturn(4);

        $this->assertSame(
            '<a href="/app/posts?tag=R%26D&amp;page=2" rel="prev">Previous</a>',
            $this->view->Pagination->previous($page)
        );

        $this->assertSame(
            '<a href="/app/posts?tag=R%26D&amp;page=4" rel="next">Next</a>',
            $this->view->Pagination->next($page)
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $container = new Container();

        $request = $container->build(ServerRequest::class, [
            'options' => [
                'uri' => '/app/posts?tag=R%26D&page=3&cursor=old',
            ],
        ]);

        $this->view = $container->build(View::class, ['request' => $request]);
    }
}
