<?php
declare(strict_types=1);

namespace Fyre\Router;

use Closure;
use DateTimeInterface;
use Fyre\Core\Attributes\SensitiveProperty;
use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\PluginRegistry;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Http\Exceptions\ForbiddenException;
use Fyre\Http\Exceptions\MethodNotAllowedException;
use Fyre\Http\Exceptions\NotFoundException;
use Fyre\Http\Uri;
use Fyre\ORM\Entity;
use Fyre\ORM\ModelRegistry;
use Fyre\Router\Exceptions\RouterException;
use Fyre\Router\Routes\ClosureRoute;
use Fyre\Router\Routes\ControllerRoute;
use Fyre\Router\Routes\RedirectRoute;
use Fyre\Utility\EnumHelper;
use Fyre\Utility\Str;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\MiddlewareInterface;
use UnitEnum;

use function array_key_exists;
use function array_map;
use function array_merge;
use function array_pop;
use function array_unique;
use function assert;
use function getservbyname;
use function hash_equals;
use function hash_hmac;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function parse_str;
use function preg_match;
use function preg_replace_callback;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strtoupper;
use function substr;
use function time;
use function trim;

/**
 * Registers routes and dispatches requests.
 */
class Router
{
    use DebugTrait;
    use MacroTrait;

    protected const DEFAULT_METHODS = [
        'CONNECT',
        'DELETE',
        'GET',
        'HEAD',
        'OPTIONS',
        'PATCH',
        'POST',
        'PUT',
        'TRACE',
    ];

    protected Uri|null $baseUri = null;

    /**
     * @var array<string, mixed>[]
     */
    protected array $groups = [];

    protected ServerRequestInterface|null $request = null;

    /**
     * @var array<string, Route>
     */
    protected array $routeAliases = [];

    /**
     * @var Route[]
     */
    protected array $routes = [];

    #[SensitiveProperty]
    protected string|null $signingKey = null;

    /**
     * Normalizes a path.
     *
     * Note: This ensures a leading slash and trims surrounding slashes, but does not
     * collapse duplicate slashes inside the path.
     *
     * @param string $path The path.
     * @return string The normalized path.
     */
    public static function normalizePath(string $path): string
    {
        return '/'.trim($path, '/');
    }

    /**
     * Constructs a Router.
     *
     * @param Container $container The Container.
     * @param ModelRegistry $modelRegistry The ModelRegistry.
     * @param RouteLocator $routeLocator The RouteLocator.
     * @param Config $config The Config.
     */
    public function __construct(
        protected Container $container,
        protected ModelRegistry $modelRegistry,
        protected RouteLocator $routeLocator,
        Config $config
    ) {
        $this->baseUri = new Uri($config->get('App.baseUri', ''));

        $key = $config->get('Router.signingKey');

        $this->signingKey = is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Clears all routes and aliases.
     */
    public function clear(): void
    {
        $this->routes = [];
        $this->routeAliases = [];
    }

    /**
     * Connects a route.
     *
     * Note: Route group settings are applied in stack order (nested groups last), and
     * middleware, placeholders and binding callbacks are merged from outer → inner → route.
     *
     * Note: For controller routes, the destination array must contain a controller class
     * name (not an instance).
     *
     * @param string $path The route path.
     * @param array{0: class-string, 1?: string}|Closure|string $destination The route destination.
     * @param string|null $scheme The route scheme.
     * @param string|null $host The route host.
     * @param int|null $port The route port.
     * @param string[]|null $methods The route methods.
     * @param array<Closure|MiddlewareInterface|string> $middleware The route middleware.
     * @param array<string, string> $placeholders The route placeholders.
     * @param string|null $as The route alias.
     * @param bool|int|null $signed Whether to sign URLs, or their default lifetime in seconds.
     * @param bool $redirect Whether the route is a redirect.
     * @param array<string, Closure> $bindingCallbacks The route binding callbacks.
     * @return Route The Route.
     *
     * @throws RouterException If a signed route has no alias or its lifetime is invalid.
     */
    public function connect(
        string $path,
        array|Closure|string $destination,
        string|null $scheme = null,
        string|null $host = null,
        int|null $port = null,
        array|null $methods = null,
        array $middleware = [],
        array $placeholders = [],
        string|null $as = null,
        bool|int|null $signed = null,
        bool $redirect = false,
        array $bindingCallbacks = []
    ): Route {
        $path = static::normalizePath($path);

        if ($destination instanceof Closure) {
            $className = ClosureRoute::class;
        } else if ($redirect) {
            $className = RedirectRoute::class;
        } else {
            $className = ControllerRoute::class;
        }

        $groupPrefixes = [];
        $groupScheme = null;
        $groupHost = null;
        $groupPort = null;
        $groupSigned = false;
        $groupMiddleware = [];
        $groupPlaceholders = [];
        $groupBindingCallbacks = [];
        $groupAs = [];

        foreach ($this->groups as $group) {
            if ($group['prefix'] && $group['prefix'] !== '/') {
                $groupPrefixes[] = static::normalizePath($group['prefix']);
            }

            if ($group['scheme'] !== null) {
                $groupScheme = $group['scheme'];
            }

            if ($group['host'] !== null) {
                $groupHost = $group['host'];
            }

            if ($group['port'] !== null) {
                $groupPort = $group['port'];
            }

            if ($group['signed'] !== null) {
                $groupSigned = $group['signed'];
            }

            $groupMiddleware = array_merge($groupMiddleware, (array) $group['middleware']);
            $groupPlaceholders = array_merge($groupPlaceholders, $group['placeholders']);
            $groupBindingCallbacks = array_merge($groupBindingCallbacks, $group['bindingCallbacks']);

            if ($group['as']) {
                $groupAs[] = $group['as'];
            }
        }

        if ($groupPrefixes !== []) {
            $path = implode('', $groupPrefixes).$path |> static::normalizePath(...);
        }

        $scheme ??= $groupScheme;
        $host ??= $groupHost;
        $port ??= $groupPort;
        $signed ??= $groupSigned;

        if ($methods !== null) {
            $methods = array_map(
                strtoupper(...),
                (array) $methods
            ) |> array_unique(...);
        }

        $middleware = array_merge($groupMiddleware, $middleware);
        $placeholders = array_merge($groupPlaceholders, $placeholders);
        $bindingCallbacks = array_merge($groupBindingCallbacks, $bindingCallbacks);

        if ($as && $groupAs !== []) {
            $as = implode('', $groupAs).$as;
        }

        if ($signed !== false && !$as) {
            throw new RouterException('Signed routes require an alias.');
        }

        if (is_int($signed) && $signed < 1) {
            throw new RouterException('The signed URL lifetime must be greater than zero.');
        }

        $route = $this->container->build($className, [
            'container' => $this->container->use(Container::class),
            'destination' => $destination,
            'path' => $path,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'methods' => $methods,
            'middleware' => $middleware,
            'placeholders' => $placeholders,
            'alias' => $as,
            'signed' => $signed,
            'bindingCallbacks' => $bindingCallbacks,
        ]);

        $this->routes[] = $route;

        if ($as) {
            $this->routeAliases[$as] = $route;
        }

        return $route;
    }

    /**
     * Connects a DELETE route.
     *
     * @param string $path The route path.
     * @param array{0: class-string, 1?: string}|Closure|string $destination The route destination.
     * @param string|null $scheme The route scheme.
     * @param string|null $host The route host.
     * @param int|null $port The route port.
     * @param string[] $methods The route methods.
     * @param array<Closure|MiddlewareInterface|string> $middleware The route middleware.
     * @param array<string, string> $placeholders The route placeholders.
     * @param string|null $as The route alias.
     * @param bool|int|null $signed Whether to sign URLs, or their default lifetime in seconds.
     * @param array<string, Closure> $bindingCallbacks The route binding callbacks.
     * @return Route The Route.
     */
    public function delete(
        string $path,
        array|Closure|string $destination,
        string|null $scheme = null,
        string|null $host = null,
        int|null $port = null,
        array $methods = ['DELETE'],
        array $middleware = [],
        array $placeholders = [],
        string|null $as = null,
        bool|int|null $signed = null,
        array $bindingCallbacks = []
    ): Route {
        return $this->connect(
            $path,
            $destination,
            $scheme,
            $host,
            $port,
            $methods,
            $middleware,
            $placeholders,
            $as,
            $signed,
            bindingCallbacks: $bindingCallbacks
        );
    }

    /**
     * Loads the attribute routes.
     *
     * Note: This expects the discovered route arrays to have keys matching
     * {@see self::connect()} parameter names (so argument unpacking uses named arguments).
     *
     * @param string[] $namespaces The namespaces.
     */
    public function discoverRoutes(array $namespaces = []): void
    {
        $routes = $this->routeLocator->discover($namespaces);

        foreach ($routes as $route) {
            $this->connect(...$route);
        }
    }

    /**
     * Connects a GET route.
     *
     * @param string $path The route path.
     * @param array{0: class-string, 1?: string}|Closure|string $destination The route destination.
     * @param string|null $scheme The route scheme.
     * @param string|null $host The route host.
     * @param int|null $port The route port.
     * @param string[] $methods The route methods.
     * @param array<Closure|MiddlewareInterface|string> $middleware The route middleware.
     * @param array<string, string> $placeholders The route placeholders.
     * @param string|null $as The route alias.
     * @param bool|int|null $signed Whether to sign URLs, or their default lifetime in seconds.
     * @param array<string, Closure> $bindingCallbacks The route binding callbacks.
     * @return Route The Route.
     */
    public function get(
        string $path,
        array|Closure|string $destination,
        string|null $scheme = null,
        string|null $host = null,
        int|null $port = null,
        array $methods = ['GET'],
        array $middleware = [],
        array $placeholders = [],
        string|null $as = null,
        bool|int|null $signed = null,
        array $bindingCallbacks = []
    ): Route {
        return $this->connect(
            $path,
            $destination,
            $scheme,
            $host,
            $port,
            $methods,
            $middleware,
            $placeholders,
            $as,
            $signed,
            bindingCallbacks: $bindingCallbacks
        );
    }

    /**
     * Returns the base URI.
     *
     * @return string|null The base URI.
     */
    public function getBaseUri(): string|null
    {
        return $this->baseUri?->getUri();
    }

    /**
     * Returns the active alias for a registered route.
     *
     * @param Route $route The route.
     * @return string|null The route alias.
     */
    public function getRouteAlias(Route $route): string|null
    {
        $alias = $route->getAlias();

        if ($alias === null || ($this->routeAliases[$alias] ?? null) !== $route) {
            return null;
        }

        return $alias;
    }

    /**
     * Returns the registered methods, applying the router defaults when omitted.
     *
     * @param Route $route The route.
     * @return string[] The HTTP methods.
     */
    public function getRouteMethods(Route $route): array
    {
        return $route->getMethods() ?? static::DEFAULT_METHODS;
    }

    /**
     * Returns the registered routes in matching order.
     *
     * @return Route[] The routes.
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    /**
     * Creates a group of routes.
     *
     * Note: Groups can be nested; options cascade and are applied to all routes connected
     * inside the callback.
     *
     * @param Closure(Router): void $callback The callback to define routes.
     * @param string|null $prefix The route prefix.
     * @param string|null $scheme The route scheme.
     * @param string|null $host The route host.
     * @param int|null $port The route port.
     * @param array<Closure|MiddlewareInterface|string> $middleware The route middleware.
     * @param array<string, string> $placeholders The route placeholders.
     * @param string|null $as The route alias.
     * @param bool|int|null $signed Whether to sign URLs, or their default lifetime in seconds.
     * @param array<string, Closure> $bindingCallbacks The route binding callbacks.
     */
    public function group(
        Closure $callback,
        string|null $prefix = null,
        string|null $scheme = null,
        string|null $host = null,
        int|null $port = null,
        array $middleware = [],
        array $placeholders = [],
        string|null $as = null,
        bool|int|null $signed = null,
        array $bindingCallbacks = []
    ): void {
        $this->groups[] = [
            'prefix' => $prefix,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'middleware' => $middleware,
            'placeholders' => $placeholders,
            'as' => $as,
            'signed' => $signed,
            'bindingCallbacks' => $bindingCallbacks,
        ];

        try {
            $this->container->call($callback, ['router' => $this]);
        } finally {
            array_pop($this->groups);
        }
    }

    /**
     * Checks a matched request against the signed route, URL and expiry.
     *
     * @param ServerRequestInterface $request The matched request.
     * @return bool Whether the signature is valid.
     */
    public function hasValidSignature(ServerRequestInterface $request): bool
    {
        $route = $request->getAttribute('route');

        if ($this->signingKey === null || !($route instanceof Route) || !$route->isSigned()) {
            return false;
        }

        $name = $this->getRouteAlias($route);

        if ($name === null) {
            return false;
        }

        $uri = $request->getUri();
        $query = $uri->getQuery();

        // Keep the exact query encoding and order used when signing.
        if (!preg_match('/\A(?:(.+)&)?signature=([a-f0-9]{64})\z/', $query, $matches)) {
            return false;
        }

        [, $unsigned, $signature] = $matches;

        $queryParams = $request->getQueryParams();
        parse_str($query, $params);

        if ($queryParams !== [] && $queryParams !== $params) {
            return false;
        }

        if (($params['signature'] ?? null) !== $signature) {
            return false;
        }

        if (isset($params['expires']) && (int) $params['expires'] <= time()) {
            return false;
        }

        $path = $uri->getPath();
        $origins = $this->getSignatureOrigins($uri);

        foreach ($origins as $origin) {
            $expected = $this->createSignature($name, $origin, $path, $unsigned);

            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Matches a request for route inspection without validating signatures or changing router state.
     *
     * @internal
     *
     * @param ServerRequestInterface $request The ServerRequest.
     * @return ServerRequestInterface The matched request.
     *
     * @throws MethodNotAllowedException If the path matched but the method was not allowed.
     * @throws NotFoundException If the route was not found.
     */
    public function matchRequest(ServerRequestInterface $request): ServerRequestInterface
    {
        $uri = $request->getUri();
        $path = $uri->getPath() |> static::normalizePath(...);

        if ($this->baseUri) {
            $basePath = $this->baseUri->getPath() |> static::normalizePath(...);

            if ($basePath !== '/' && ($path === $basePath || str_starts_with($path, $basePath.'/'))) {
                $path = substr($path, strlen($basePath)) |> static::normalizePath(...);
            }
        }

        $request = $request->withAttribute('relativePath', $path);
        $method = $request->getMethod();
        $allowedMethods = [];
        $headRequest = null;

        foreach ($this->routes as $route) {
            $newRequest = $route->matchRequest($request);

            if ($newRequest === null) {
                continue;
            }

            $methods = $this->getRouteMethods($route);

            if (in_array($method, $methods, true)) {
                return $newRequest;
            }

            if ($method === 'HEAD' && in_array('GET', $methods, true)) {
                $headRequest ??= $newRequest;
            }

            $allowedMethods = array_merge($allowedMethods, $methods);
        }

        if ($headRequest !== null) {
            return $headRequest;
        }

        if ($allowedMethods === []) {
            throw new NotFoundException(sprintf(
                'No route found for the path `%s`.',
                $path
            ));
        }

        if (in_array('GET', $allowedMethods, true)) {
            $allowedMethods[] = 'HEAD';
        }

        $allowedMethods = array_unique($allowedMethods);

        throw new MethodNotAllowedException(headers: [
            'Allow' => implode(', ', $allowedMethods),
        ]);
    }

    /**
     * Parses a ServerRequest.
     *
     * Note: This sets the `relativePath` request attribute and stores the matched request
     * internally for subsequent URL generation.
     *
     * @param ServerRequestInterface $request The ServerRequest.
     * @return ServerRequestInterface A new ServerRequest.
     *
     * @throws ForbiddenException If the matched route requires a valid signature.
     * @throws MethodNotAllowedException If the path matched but the method was not allowed.
     * @throws NotFoundException If the route was not found.
     */
    public function parseRequest(ServerRequestInterface $request): ServerRequestInterface
    {
        $request = $this->matchRequest($request);
        $route = $request->getAttribute('route');

        assert($route instanceof Route);

        if ($route->isSigned() && !$this->hasValidSignature($request)) {
            throw new ForbiddenException('Invalid or expired signed URL.');
        }

        return $this->request = $request;
    }

    /**
     * Connects a PATCH route.
     *
     * @param string $path The route path.
     * @param array{0: class-string, 1?: string}|Closure|string $destination The route destination.
     * @param string|null $scheme The route scheme.
     * @param string|null $host The route host.
     * @param int|null $port The route port.
     * @param string[] $methods The route methods.
     * @param array<Closure|MiddlewareInterface|string> $middleware The route middleware.
     * @param array<string, string> $placeholders The route placeholders.
     * @param string|null $as The route alias.
     * @param bool|int|null $signed Whether to sign URLs, or their default lifetime in seconds.
     * @param array<string, Closure> $bindingCallbacks The route binding callbacks.
     * @return Route The Route.
     */
    public function patch(
        string $path,
        array|Closure|string $destination,
        string|null $scheme = null,
        string|null $host = null,
        int|null $port = null,
        array $methods = ['PATCH'],
        array $middleware = [],
        array $placeholders = [],
        string|null $as = null,
        bool|int|null $signed = null,
        array $bindingCallbacks = []
    ): Route {
        return $this->connect(
            $path,
            $destination,
            $scheme,
            $host,
            $port,
            $methods,
            $middleware,
            $placeholders,
            $as,
            $signed,
            bindingCallbacks: $bindingCallbacks
        );
    }

    /**
     * Mounts a plugin's routes inside a route group.
     *
     * @param string $name The registered plugin name.
     * @param string|null $prefix The path prefix, defaulting to the plugin name in kebab case.
     * @param string|null $as The alias prefix, defaulting to the kebab-case plugin name followed by a dot.
     */
    public function plugin(string $name, string|null $prefix = null, string|null $as = null): void
    {
        $plugin = $this->container->use(PluginRegistry::class)->use($name);
        $slug = Str::kebab($name);

        $this->group(
            $plugin->routes(...),
            prefix: $prefix ?? $slug,
            as: $as ?? $slug.'.'
        );
    }

    /**
     * Connects a POST route.
     *
     * @param string $path The route path.
     * @param array{0: class-string, 1?: string}|Closure|string $destination The route destination.
     * @param string|null $scheme The route scheme.
     * @param string|null $host The route host.
     * @param int|null $port The route port.
     * @param string[] $methods The route methods.
     * @param array<Closure|MiddlewareInterface|string> $middleware The route middleware.
     * @param array<string, string> $placeholders The route placeholders.
     * @param string|null $as The route alias.
     * @param bool|int|null $signed Whether to sign URLs, or their default lifetime in seconds.
     * @param array<string, Closure> $bindingCallbacks The route binding callbacks.
     * @return Route The Route.
     */
    public function post(
        string $path,
        array|Closure|string $destination,
        string|null $scheme = null,
        string|null $host = null,
        int|null $port = null,
        array $methods = ['POST'],
        array $middleware = [],
        array $placeholders = [],
        string|null $as = null,
        bool|int|null $signed = null,
        array $bindingCallbacks = []
    ): Route {
        return $this->connect(
            $path,
            $destination,
            $scheme,
            $host,
            $port,
            $methods,
            $middleware,
            $placeholders,
            $as,
            $signed,
            bindingCallbacks: $bindingCallbacks
        );
    }

    /**
     * Connects a PUT route.
     *
     * @param string $path The route path.
     * @param array{0: class-string, 1?: string}|Closure|string $destination The route destination.
     * @param string|null $scheme The route scheme.
     * @param string|null $host The route host.
     * @param int|null $port The route port.
     * @param string[] $methods The route methods.
     * @param array<Closure|MiddlewareInterface|string> $middleware The route middleware.
     * @param array<string, string> $placeholders The route placeholders.
     * @param string|null $as The route alias.
     * @param bool|int|null $signed Whether to sign URLs, or their default lifetime in seconds.
     * @param array<string, Closure> $bindingCallbacks The route binding callbacks.
     * @return Route The Route.
     */
    public function put(
        string $path,
        array|Closure|string $destination,
        string|null $scheme = null,
        string|null $host = null,
        int|null $port = null,
        array $methods = ['PUT'],
        array $middleware = [],
        array $placeholders = [],
        string|null $as = null,
        bool|int|null $signed = null,
        array $bindingCallbacks = []
    ): Route {
        return $this->connect(
            $path,
            $destination,
            $scheme,
            $host,
            $port,
            $methods,
            $middleware,
            $placeholders,
            $as,
            $signed,
            bindingCallbacks: $bindingCallbacks
        );
    }

    /**
     * Connects a redirect route.
     *
     * @param string $path The route path.
     * @param string $destination The route destination.
     * @param string|null $scheme The route scheme.
     * @param string|null $host The route host.
     * @param int|null $port The route port.
     * @param string[]|null $methods The route methods.
     * @param array<Closure|MiddlewareInterface|string> $middleware The route middleware.
     * @param array<string, string> $placeholders The route placeholders.
     * @param string|null $as The route alias.
     * @param bool|int|null $signed Whether to sign URLs, or their default lifetime in seconds.
     * @return Route The Route.
     */
    public function redirect(
        string $path,
        string $destination,
        string|null $scheme = null,
        string|null $host = null,
        int|null $port = null,
        array|null $methods = null,
        array $middleware = [],
        array $placeholders = [],
        string|null $as = null,
        bool|int|null $signed = null
    ): Route {
        return $this->connect(
            $path,
            $destination,
            $scheme,
            $host,
            $port,
            $methods,
            $middleware,
            $placeholders,
            $as,
            $signed,
            redirect: true
        );
    }

    /**
     * Generates a URL for a named route.
     *
     * Note: The special argument keys `?` and `#` are used for query parameters and
     * fragment respectively. Placeholder values may be {@see Entity} instances, in which
     * case the route key field is used.
     *
     * @param string $name The name.
     * @param array<string, mixed> $arguments The route arguments.
     * @param string|null $scheme The route scheme.
     * @param string|null $host The route host.
     * @param int|null $port The route port.
     * @param bool|null $full Whether to use a full URL.
     * @param DateTimeInterface|int|null $expires The signed URL expiry time or Unix timestamp.
     * @return string The URL.
     *
     * @throws RouterException If the alias, route arguments or signing options are invalid.
     */
    public function url(
        string $name,
        array $arguments = [],
        string|null $scheme = null,
        string|null $host = null,
        int|null $port = null,
        bool|null $full = null,
        DateTimeInterface|int|null $expires = null
    ): string {
        if (!isset($this->routeAliases[$name])) {
            throw new RouterException(sprintf(
                'Route alias `%s` does not exist.',
                $name
            ));
        }

        $query = $arguments['?'] ?? null;
        $fragment = $arguments['#'] ?? null;

        unset($arguments['?'], $arguments['#']);

        $route = $this->routeAliases[$name];

        if ($expires !== null && !$route->isSigned()) {
            throw new RouterException('An expiry requires a signed route.');
        }

        if ($host !== null) {
            $host = new Uri()
                ->withHost($host)
                ->getHost();
        }

        $scheme ??= $route->getScheme();
        $host ??= $route->getHost();
        $port ??= $route->getPort();

        $destination = $route->getPath();
        $placeholders = $route->getPlaceholders();

        $destination = (string) preg_replace_callback(Route::PLACEHOLDER_REGEXP, function(array $match) use ($arguments, $placeholders): string {
            [$name, $field, $optional] = Route::parsePlaceholder($match[2]);

            $value = $arguments[$name] ?? null;

            if (!$optional && $value === null) {
                throw new RouterException(sprintf(
                    'Router parameter `%s` is missing.',
                    $name
                ));
            }

            if ($value === null) {
                return '';
            }

            if ($value instanceof Entity) {
                $Model = ((string) $value->getModelAlias()) |> $this->modelRegistry->use(...);
                $field ??= $Model->getRouteKey();

                $value = $value->get($field);
            }

            if ($value instanceof UnitEnum) {
                $value = EnumHelper::normalizeValue($value);
            }

            $value = (string) $value;

            $pattern = $placeholders[$name] ?? '([^/]+)';

            if (!preg_match('`\A'.$pattern.'\z`u', $value)) {
                throw new RouterException(sprintf(
                    'Route parameter `%s` is not valid.',
                    $name
                ));
            }

            return $match[1].$value;
        }, $destination);

        if ($this->baseUri) {
            $basePath = $this->baseUri->getPath() |> static::normalizePath(...);

            if ($basePath !== '/') {
                $destination = $basePath.$destination;
            }
        }

        if ($this->request) {
            $requestUri = $this->request->getUri();

            $scheme ??= $requestUri->getScheme();
            $host ??= $requestUri->getHost();
            $port ??= $requestUri->getPort();

            $full ??=
                $scheme !== $requestUri->getScheme() ||
                $host !== $requestUri->getHost() ||
                (
                    $port !== null &&
                    $port !== ($requestUri->getPort() ?? getservbyname($requestUri->getScheme(), 'tcp'))
                );
        } else {
            $full ??= true;
        }

        $uri = new Uri();

        if ($full) {
            if ($this->baseUri) {
                $scheme ??= $this->baseUri->getScheme();
                $host ??= $this->baseUri->getHost();
                $port ??= $this->baseUri->getPort();
            }

            $scheme ??= '';
            $host ??= '';

            $uri = $uri
                ->withScheme($scheme)
                ->withHost($host)
                ->withPort($port);
        }

        $uri = $uri->withPath($destination);

        if ($route->isSigned()) {
            $uri = $this->signUrl($name, $uri, $query ?? [], $expires);
        } else if ($query) {
            $uri = $uri->withQueryParams($query);
        }

        if ($fragment) {
            $uri = $uri->withFragment($fragment);
        }

        return $uri->getUri();
    }

    /**
     * Signs the route alias and encoded URL without the client-side fragment.
     *
     * @param string $name The route alias.
     * @param string $origin The origin included in the generated URL.
     * @param string $path The route path including the base path.
     * @param string $query The unsigned query string.
     * @return string The signature.
     *
     * @throws RouterException If the signing key is missing.
     */
    protected function createSignature(string $name, string $origin, string $path, string $query): string
    {
        if ($this->signingKey === null) {
            throw new RouterException('A non-empty `Router.signingKey` is required for signed URLs.');
        }

        $payload = implode("\n", ['fyre.signed-url', $name, $origin, $path, $query]);

        return hash_hmac('sha256', $payload, $this->signingKey);
    }

    /**
     * Returns the URI's origin first, followed by forms a browser could have expanded.
     *
     * @param UriInterface $uri The URI.
     * @return non-empty-array<int, string> The possible signed origins.
     */
    protected function getSignatureOrigins(UriInterface $uri): array
    {
        $authority = $uri->getAuthority();

        if ($authority === '') {
            return [''];
        }

        $scheme = $uri->getScheme();
        $host = '//'.$authority;

        return $scheme === '' ?
            [$host, ''] :
            [$scheme.':'.$host, $host, ''];
    }

    /**
     * Adds the expiry and signature to a named route's URL.
     *
     * @param string $name The route alias.
     * @param Uri $uri The route URI.
     * @param array<string, mixed> $query The query parameters.
     * @param DateTimeInterface|int|null $expires The expiry time or Unix timestamp.
     * @return Uri The signed URI.
     *
     * @throws RouterException If the key is missing or a reserved query parameter is supplied.
     */
    protected function signUrl(string $name, Uri $uri, array $query, DateTimeInterface|int|null $expires): Uri
    {
        if (array_key_exists('signature', $query) || array_key_exists('expires', $query)) {
            throw new RouterException('Signed URLs reserve the `signature` and `expires` query parameters.');
        }

        $ttl = $this->routeAliases[$name]->getSignatureTtl();

        if ($expires !== null) {
            $query['expires'] = $expires instanceof DateTimeInterface ? $expires->getTimestamp() : $expires;
        } else if ($ttl !== null) {
            $query['expires'] = time() + $ttl;
        }

        [$origin] = $this->getSignatureOrigins($uri);
        $encoded = $uri->withQueryParams($query)->getQuery();

        $query['signature'] = $this->createSignature($name, $origin, $uri->getPath(), $encoded);

        return $uri->withQueryParams($query);
    }
}
