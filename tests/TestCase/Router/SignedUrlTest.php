<?php
declare(strict_types=1);

namespace Tests\TestCase\Router;

use DateTimeImmutable;
use Fyre\Core\Config;
use Fyre\Core\Engine;
use Fyre\Core\Loader;
use Fyre\DB\Pagination\CursorPage;
use Fyre\DB\Pagination\PageWithTotal;
use Fyre\Http\Exceptions\ForbiddenException;
use Fyre\Http\Exceptions\MethodNotAllowedException;
use Fyre\Http\Factories\ServerRequestFactory;
use Fyre\Http\Uri;
use Fyre\Router\Exceptions\RouterException;
use Fyre\Router\RouteHandler;
use Fyre\Router\Router;
use Fyre\View\View;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

use function count;
use function html_entity_decode;
use function parse_str;
use function preg_match_all;
use function str_replace;
use function time;

final class SignedUrlTest extends TestCase
{
    protected Engine $app;

    protected int $calls = 0;

    protected Router $router;

    /**
     * @return array<string, array{string, string}>
     */
    public static function alteredLinkProvider(): array
    {
        return [
            'host' => ['example.com', 'other.example'],
            'scheme' => ['https:', 'http:'],
            'base path' => ['/app/', '/'],
            'route argument' => ['/files/1', '/files/2'],
            'query encoding' => ['one+two', 'one%20two'],
            'repeated query parameter' => ['q=', 'q=extra&q='],
            'expiry' => ['expires=', 'expires=9'],
        ];
    }

    public function testAbsoluteLink(): void
    {
        $url = $this->router->url('download', [
            'id' => 1,
            '?' => [
                'filter' => ['a+b & c', 'x/y'],
                'empty' => '',
            ],
            '#' => 'details',
        ], full: true, expires: new DateTimeImmutable('+1 hour'));

        $this->assertStringStartsWith(
            'https://example.com/app/files/1?filter%5B0%5D=a%2Bb+%26+c&filter%5B1%5D=x%2Fy&empty=&expires=',
            $url
        );

        $this->assertStringEndsWith('#details', $url);

        $params = Uri::createFromString($url)->getQueryParams();

        $request = $this->app->use(ServerRequestFactory::class)
            ->createServerRequest('GET', $url)
            ->withQueryParams($params)
            |> $this->router->parseRequest(...);

        $response = $this->app->use(RouteHandler::class)->handle($request);

        $this->assertSame(
            'Download',
            (string) $response->getBody()
        );

        $this->assertSame(1, $this->calls);
    }

    public function testAllowedMethods(): void
    {
        $methods = ['POST', 'PUT', 'PATCH', 'DELETE'];

        $this->router->connect(
            'items/{id}',
            static fn(): string => 'Success',
            methods: $methods,
            as: 'items',
            signed: true
        );

        $url = $this->router->url('items', ['id' => 1]);
        $handler = $this->app->use(RouteHandler::class);

        foreach ($methods as $method) {
            $request = $this->match($url, $method);
            $response = $handler->handle($request);

            $this->assertSame(
                'Success',
                (string) $response->getBody()
            );
        }
    }

    #[DataProvider('alteredLinkProvider')]
    public function testAlteredLink(string $search, string $replacement): void
    {
        $url = $this->router->url('download', [
            'id' => 1,
            '?' => ['q' => 'one two'],
        ], full: true, expires: time() + 3600);

        $altered = str_replace($search, $replacement, $url);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionCode(403);

        $this->match($altered);
    }

    public function testAppendedQueryParameter(): void
    {
        $url = $this->router->url('download', ['id' => 1]);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionCode(403);

        $this->match($url.'&extra=1');
    }

    public function testAppendedSignature(): void
    {
        $url = $this->router->url('download', ['id' => 1]);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionCode(403);

        $this->match($url.'&signature=invalid');
    }

    public function testDefaultLifetime(): void
    {
        $this->router->get('preview', static fn(): string => '', as: 'preview', signed: 900);

        $start = time();
        $url = $this->router->url('preview');
        $end = time();

        $query = Uri::createFromString($url)->getQueryParams();
        $expires = (int) $query['expires'];

        $this->assertGreaterThanOrEqual($start + 900, $expires);
        $this->assertLessThanOrEqual($end + 900, $expires);

        $request = $this->match($url);

        $this->assertTrue($this->router->hasValidSignature($request));
    }

    public function testDifferentRouteAtSamePath(): void
    {
        $this->router->post('files/{id}', static fn(): string => 'Upload', as: 'upload', signed: true);

        $url = $this->router->url('download', ['id' => 1]);

        $this->expectException(ForbiddenException::class);

        $this->match($url, 'POST');
    }

    public function testDiscoveredRoutes(): void
    {
        $this->app->use(Loader::class)->addNamespaces([
            'Tests' => 'tests',
        ]);

        $this->router->clear();
        $this->router->discoverRoutes(['Tests\Mock\Controllers\Signed']);

        $url = $this->router->url('files.download', ['id' => 1]);

        $this->assertStringStartsWith(
            'https://example.com/app/files/1?expires=',
            $url
        );

        $request = $this->match($url);

        $this->assertTrue($this->router->hasValidSignature($request));

        $this->assertSame(
            '/app/files',
            $this->router->url('files.index', full: false)
        );
    }

    public function testExpiredLinkStopsDispatch(): void
    {
        $url = $this->router->url('download', ['id' => 1], expires: time() - 1);

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionCode(403);

        try {
            $request = $this->match($url);

            $this->app->use(RouteHandler::class)->handle($request);
        } finally {
            $this->assertSame(0, $this->calls);
        }
    }

    public function testExpiryOverride(): void
    {
        $this->router->get('preview', static fn(): string => '', as: 'preview', signed: 900);

        $expires = time() + 60;
        $url = $this->router->url('preview', expires: $expires);

        $query = Uri::createFromString($url)->getQueryParams();

        $this->assertSame((string) $expires, $query['expires']);

        $request = $this->match($url);

        $this->assertTrue($this->router->hasValidSignature($request));
    }

    public function testGroup(): void
    {
        $this->router->group(static function(Router $router): void {
            $router->redirect('old', '/new', as: 'old');
            $router->get('public', static fn(): string => '', as: 'public', signed: false);
        }, prefix: 'docs', as: 'docs.', signed: true);

        $url = $this->router->url('docs.old', full: false);

        $this->assertStringStartsWith('/app/docs/old?signature=', $url);

        $request = $this->match($url);

        $this->assertTrue($this->router->hasValidSignature($request));

        $this->assertSame(
            '/app/docs/public',
            $this->router->url('docs.public', full: false)
        );
    }

    public function testInvalidLifetime(): void
    {
        $this->expectException(RouterException::class);
        $this->expectExceptionMessageIs('The signed URL lifetime must be greater than zero.');

        $this->router->get('preview', static fn(): string => '', as: 'preview', signed: 0);
    }

    public function testMethodNotAllowed(): void
    {
        $url = $this->router->url('download', ['id' => 1]);

        $this->expectException(MethodNotAllowedException::class);

        $this->match($url, 'POST');
    }

    public function testMissingAlias(): void
    {
        $this->expectException(RouterException::class);
        $this->expectExceptionMessageIs('Signed routes require an alias.');

        $this->router->get('preview', static fn(): string => '', signed: true);
    }

    public function testMissingKey(): void
    {
        $router = new Engine(new Loader())->use(Router::class);
        $router->get('files', static fn(): string => '', as: 'files', signed: true);

        $this->expectException(RouterException::class);
        $this->expectExceptionMessageIs('A non-empty `Router.signingKey` is required for signed URLs.');

        $router->url('files');
    }

    public function testMissingSignatureDoesNotFallThrough(): void
    {
        $this->router->get('files/{id}', static fn(): string => 'Public');

        $this->expectException(ForbiddenException::class);

        $this->match('/app/files/1');
    }

    public function testMissingSignatureOnHeadFallback(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->match('/app/files/1', 'HEAD');
    }

    public function testPaginationLinks(): void
    {
        $this->router->get('reports/{id}', static fn(): string => '', as: 'reports', signed: 900);

        $expires = time() + 60;
        $url = $this->router->url('reports', [
            'id' => 42,
            '?' => ['tag' => 'R&D', 'page' => 2],
        ], full: true, expires: $expires);

        $request = $this->match($url);
        $view = $this->app->build(View::class, ['request' => $request]);

        $page = $this->createStub(PageWithTotal::class);
        $page->method('currentPage')->willReturn(2);
        $page->method('totalPages')->willReturn(3);
        $page->method('nextPage')->willReturn(3);

        $this->assertPaginationLinks(
            $view->Pagination->next($page),
            $expires,
            [['page' => '3']]
        );

        $this->assertPaginationLinks(
            $view->Pagination->numbers($page),
            $expires,
            [
                ['page' => '1'],
                ['page' => '3'],
            ]
        );

        $cursor = $this->createStub(CursorPage::class);
        $cursor->method('previousCursor')->willReturn('before');

        $this->assertPaginationLinks(
            $view->Pagination->previous($cursor),
            $expires,
            [['cursor' => 'before']]
        );

        $this->assertPaginationLinks(
            $view->Pagination->sort('name'),
            $expires,
            [['sort' => 'name', 'direction' => 'asc']]
        );
    }

    public function testProtocolRelativeLink(): void
    {
        $this->app->use(Config::class)->set('App.baseUri', '/app');

        $this->router = $this->app->build(Router::class);
        $this->router->get(
            'preview',
            static fn(): string => '',
            host: 'example.com',
            as: 'preview',
            signed: true
        );

        $url = $this->router->url('preview');

        $this->assertStringStartsWith('//example.com/app/preview?signature=', $url);

        $https = $this->match('https:'.$url);
        $http = $this->match('http:'.$url);

        $this->assertTrue($this->router->hasValidSignature($https));
        $this->assertTrue($this->router->hasValidSignature($http));

        $otherHost = $https->getUri()->withHost('other.example');

        $this->assertFalse(
            $this->router->hasValidSignature($https->withUri($otherHost))
        );
    }

    public function testRelativeLink(): void
    {
        $url = $this->router->url('download', ['id' => 2], full: false);

        $this->assertStringStartsWith('/app/files/2?signature=', $url);

        $absolute = 'https://example.com'.$url;
        $get = $this->match($absolute);
        $head = $this->match($absolute, 'HEAD');

        $this->assertTrue($this->router->hasValidSignature($get));
        $this->assertTrue($this->router->hasValidSignature($head));
    }

    public function testReplacedQueryParams(): void
    {
        $url = $this->router->url('download', ['id' => 1]);
        $request = $this->match($url);

        $this->assertFalse(
            $this->router->hasValidSignature($request->withQueryParams(['extra' => '1']))
        );
    }

    public function testReservedParameters(): void
    {
        $this->expectException(RouterException::class);
        $this->expectExceptionMessageIs('Signed URLs reserve the `signature` and `expires` query parameters.');

        $this->router->url('download', [
            'id' => 1,
            '?' => ['expires' => 123],
        ]);
    }

    public function testUnsignedRoute(): void
    {
        $this->router->get('public', static fn(): string => 'Public', as: 'public');

        $url = $this->router->url('public', [
            '?' => ['expires' => 123],
        ], full: false);

        $this->assertSame('/app/public?expires=123', $url);

        $request = $this->match($url);
        $response = $this->app->use(RouteHandler::class)->handle($request);

        $this->assertSame(
            'Public',
            (string) $response->getBody()
        );
    }

    public function testUnsignedRouteExpiry(): void
    {
        $this->router->get('public', static fn(): string => '', as: 'public');

        $this->expectException(RouterException::class);
        $this->expectExceptionMessageIs('An expiry requires a signed route.');

        $this->router->url('public', expires: time() + 60);
    }

    /**
     * @param array<string, string>[] $queries The expected pagination parameters for each link.
     */
    protected function assertPaginationLinks(string $html, int $expires, array $queries): void
    {
        preg_match_all('/href="([^"]+)"/', $html, $matches);

        $this->assertCount(count($queries), $matches[1]);

        foreach ($matches[1] as $index => $href) {
            $url = html_entity_decode($href);

            $this->assertStringStartsWith('https://example.com/app/reports/42?', $url);

            $request = $this->match($url);

            parse_str($request->getUri()->getQuery(), $params);
            unset($params['signature']);

            $this->assertArraysAreIdentical(
                [
                    'tag' => 'R&D',
                    ...$queries[$index],
                    'expires' => (string) $expires,
                ],
                $params
            );
        }
    }

    protected function match(string $url, string $method = 'GET'): ServerRequestInterface
    {
        return $this->app->use(ServerRequestFactory::class)
            ->createServerRequest($method, $url)
            |> $this->router->parseRequest(...);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->app = new Engine(new Loader());

        $this->app->use(Config::class)
            ->set('App.baseUri', 'https://example.com/app')
            ->set('Router.signingKey', 'test-key');

        $this->router = $this->app->use(Router::class);
        $this->router->get('files/{id}', function(): string {
            $this->calls++;

            return 'Download';
        }, as: 'download', signed: true);
    }
}
