<?php
declare(strict_types=1);

namespace Fyre\Core;

use Fyre\Auth\Auth;
use Fyre\Auth\Identifier;
use Fyre\Auth\Middleware\AuthenticatedMiddleware;
use Fyre\Auth\Middleware\AuthMiddleware;
use Fyre\Auth\Middleware\AuthorizedMiddleware;
use Fyre\Auth\Middleware\UnauthenticatedMiddleware;
use Fyre\Auth\PolicyRegistry;
use Fyre\Cache\CacheManager;
use Fyre\Console\CommandRunner;
use Fyre\Console\Console;
use Fyre\Core\Middleware\ErrorHandlerMiddleware;
use Fyre\DB\ConnectionManager;
use Fyre\DB\Forge\ForgeRegistry;
use Fyre\DB\Migration\MigrationRunner;
use Fyre\DB\Schema\SchemaRegistry;
use Fyre\DB\Seed\SeederRunner;
use Fyre\DB\TypeParser;
use Fyre\Event\EventManager;
use Fyre\Event\Traits\EventDispatcherTrait;
use Fyre\Http\ClientResponse;
use Fyre\Http\Factories\RequestFactory;
use Fyre\Http\Factories\ResponseFactory;
use Fyre\Http\Factories\ServerRequestFactory;
use Fyre\Http\Factories\StreamFactory;
use Fyre\Http\Factories\UploadedFileFactory;
use Fyre\Http\Factories\UriFactory;
use Fyre\Http\Middleware\SessionMiddleware;
use Fyre\Http\MiddlewareQueue;
use Fyre\Http\MiddlewareRegistry;
use Fyre\Http\ServerRequest;
use Fyre\Http\Session\Session;
use Fyre\Log\LogManager;
use Fyre\Mail\MailManager;
use Fyre\ORM\EntityLocator;
use Fyre\ORM\ModelRegistry;
use Fyre\Queue\QueueManager;
use Fyre\Router\Middleware\RouterMiddleware;
use Fyre\Router\Middleware\SubstituteBindingsMiddleware;
use Fyre\Router\RouteLocator;
use Fyre\Router\Router;
use Fyre\Scheduling\Schedule;
use Fyre\Security\ContentSecurityPolicy;
use Fyre\Security\CsrfProtection;
use Fyre\Security\Encryption\EncryptionManager;
use Fyre\Security\Middleware\CorsMiddleware;
use Fyre\Security\Middleware\CspMiddleware;
use Fyre\Security\Middleware\CsrfProtectionMiddleware;
use Fyre\Storage\StorageManager;
use Fyre\TestSuite\Benchmark;
use Fyre\TestSuite\Fixture\FixtureRegistry;
use Fyre\TestSuite\Timer;
use Fyre\Utility\Formatter;
use Fyre\Utility\FormBuilder;
use Fyre\Utility\HtmlHelper;
use Fyre\Utility\Inflector;
use Fyre\Utility\Path;
use Fyre\View\CellRegistry;
use Fyre\View\HelperRegistry;
use Fyre\View\TemplateLocator;
use InvalidArgumentException;
use Override;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use RuntimeException;

use function defined;
use function file_exists;

/**
 * Configures core services and application bindings.
 *
 * @phpstan-consistent-constructor
 */
class Engine extends Container
{
    use EventDispatcherTrait;

    /**
     * {@inheritDoc}
     */
    #[Override]
    public static function getInstance(): Container
    {
        return static::$instance ??= new static(new Loader());
    }

    /**
     * Constructs an Engine.
     *
     * @param Loader $loader The Loader.
     */
    public function __construct(Loader $loader)
    {
        parent::__construct();

        $this->instance(Loader::class, $loader);

        $this
            ->bind(
                ClientResponse::class,
                static fn(ResponseFactory $factory, array $options = []): ClientResponse => $factory->createFromOptions($options)
            )
            ->bind(
                ServerRequestInterface::class,
                fn(): ServerRequest => $this->use(ServerRequest::class)
            )
            ->scoped(Auth::class)
            ->scoped(Benchmark::class)
            ->scoped(ContentSecurityPolicy::class)
            ->scoped(CsrfProtection::class)
            ->scoped(
                MiddlewareQueue::class,
                function(): MiddlewareQueue {
                    $middlewareQueue = $this->build(MiddlewareQueue::class) |> $this->middleware(...);

                    $this->dispatchEvent('Engine.buildMiddleware', ['middleware' => $middlewareQueue]);

                    return $middlewareQueue;
                }
            )
            ->scoped(
                MiddlewareRegistry::class,
                fn(): MiddlewareRegistry => $this->build(MiddlewareRegistry::class)
                    ->map('auth', AuthMiddleware::class)
                    ->map('authenticated', AuthenticatedMiddleware::class)
                    ->map('bindings', SubstituteBindingsMiddleware::class)
                    ->map('can', AuthorizedMiddleware::class)
                    ->map('cors', CorsMiddleware::class)
                    ->map('csp', CspMiddleware::class)
                    ->map('csrf', CsrfProtectionMiddleware::class)
                    ->map('error', ErrorHandlerMiddleware::class)
                    ->map('router', RouterMiddleware::class)
                    ->map('session', SessionMiddleware::class)
                    ->map('unauthenticated', UnauthenticatedMiddleware::class)
            )
            ->scoped(
                ServerRequest::class,
                fn(ServerRequestFactory $factory, array|null $options = null): ServerRequest => $options === null ?
                    $factory->createFromGlobals() :
                    $factory->createFromOptions($options)
            )
            ->scoped(Timer::class)
            ->singleton(CacheManager::class)
            ->singleton(
                CellRegistry::class,
                fn(): CellRegistry => $this->build(CellRegistry::class)
                    ->addNamespace('App\Cells')
            )
            ->singleton(
                CommandRunner::class,
                fn(): CommandRunner => $this->build(CommandRunner::class)
                    ->addNamespace('App\Commands')
                    ->addNamespace('Fyre\Commands')
            )
            ->singleton(
                Config::class,
                function(): Config {
                    $config = $this->build(Config::class);

                    if (defined('CONFIG')) {
                        $config->addPath(CONFIG);
                    }

                    return $config;
                }
            )
            ->singleton(ConnectionManager::class)
            ->singleton(Console::class)
            ->singleton(EncryptionManager::class)
            ->singleton(
                EntityLocator::class,
                fn(): EntityLocator => $this->build(EntityLocator::class)
                    ->addNamespace('App\Entities')
            )
            ->singleton(ErrorHandler::class)
            ->singleton(
                EventManager::class,
                fn(): EventManager => $this->build(EventManager::class, [
                    'parentEventManager' => null,
                ])
            )
            ->singleton(
                FixtureRegistry::class,
                fn(): FixtureRegistry => $this->build(FixtureRegistry::class)
                    ->addNamespace('Tests\Fixtures')
            )
            ->singleton(ForgeRegistry::class)
            ->singleton(Formatter::class)
            ->singleton(FormBuilder::class)
            ->singleton(
                HelperRegistry::class,
                fn(): HelperRegistry => $this->build(HelperRegistry::class)
                    ->addNamespace('App\Helpers')
            )
            ->singleton(HtmlHelper::class)
            ->singleton(Identifier::class)
            ->singleton(Inflector::class)
            ->singleton(
                Lang::class,
                function(): Lang {
                    $lang = $this->build(Lang::class);

                    if (defined('LANG')) {
                        $lang->addPath(LANG);
                    }

                    return $lang->addPath(Path::join(__DIR__, '../../lang'));
                }
            )
            ->singleton(LogManager::class)
            ->singleton(MailManager::class)
            ->singleton(Make::class)
            ->singleton(
                MigrationRunner::class,
                fn(): MigrationRunner => $this->build(MigrationRunner::class)
                    ->addNamespace('App\Migrations')
            )
            ->singleton(
                ModelRegistry::class,
                fn(): ModelRegistry => $this->build(ModelRegistry::class)
                    ->addNamespace('App\Models')
            )
            ->singleton(
                PluginRegistry::class,
                fn(): PluginRegistry => $this->build(PluginRegistry::class, ['app' => $this])
            )
            ->singleton(
                PolicyRegistry::class,
                fn(): PolicyRegistry => $this->build(PolicyRegistry::class)
                    ->addNamespace('App\Policies')
            )
            ->singleton(QueueManager::class)
            ->singleton(RequestFactory::class)
            ->singleton(RequestFactoryInterface::class, RequestFactory::class)
            ->singleton(ResponseFactory::class)
            ->singleton(ResponseFactoryInterface::class, ResponseFactory::class)
            ->singleton(RouteLocator::class)
            ->singleton(Router::class, function(): Router {
                $router = $this->build(Router::class);

                if (defined('CONFIG')) {
                    $routesPath = Path::join(CONFIG, 'routes.php');

                    if (file_exists($routesPath)) {
                        require $routesPath;
                    }
                }

                return $router;
            })
            ->singleton(Schedule::class, function(): Schedule {
                $schedule = $this->build(Schedule::class);

                if (defined('CONFIG')) {
                    $schedulePath = Path::join(CONFIG, 'schedule.php');

                    if (file_exists($schedulePath)) {
                        require $schedulePath;
                    }
                }

                return $schedule;
            })
            ->singleton(SchemaRegistry::class)
            ->singleton(
                SeederRunner::class,
                fn(): SeederRunner => $this->build(SeederRunner::class)
                    ->addNamespace('App\Seeders')
            )
            ->singleton(ServerRequestFactory::class)
            ->singleton(ServerRequestFactoryInterface::class, ServerRequestFactory::class)
            ->singleton(Session::class)
            ->singleton(StorageManager::class)
            ->singleton(StreamFactory::class)
            ->singleton(StreamFactoryInterface::class, StreamFactory::class)
            ->singleton(
                TemplateLocator::class,
                function(): TemplateLocator {
                    $templateLocator = $this->build(TemplateLocator::class);

                    if (defined('TEMPLATES')) {
                        $templateLocator->addPath(TEMPLATES);
                    }

                    return $templateLocator;
                }
            )
            ->singleton(TypeParser::class)
            ->singleton(UploadedFileFactory::class)
            ->singleton(UploadedFileFactoryInterface::class, UploadedFileFactory::class)
            ->singleton(UriFactory::class)
            ->singleton(UriFactoryInterface::class, UriFactory::class);
    }

    /**
     * Registers a plugin once per application.
     *
     * @param class-string<Plugin> $className The plugin class name.
     * @return static The Engine instance.
     *
     * @throws InvalidArgumentException If the plugin class is invalid or its name is already in use.
     * @throws RuntimeException If a previous plugin failed to boot.
     */
    public function addPlugin(string $className): static
    {
        $this->use(PluginRegistry::class)->add($className);

        return $this;
    }

    /**
     * Returns the EventManager.
     *
     * @return EventManager The EventManager instance.
     */
    public function getEventManager(): EventManager
    {
        return $this->use(EventManager::class);
    }

    /**
     * Builds application middleware.
     *
     * @param MiddlewareQueue $queue The MiddlewareQueue.
     * @return MiddlewareQueue The MiddlewareQueue instance.
     */
    public function middleware(MiddlewareQueue $queue): MiddlewareQueue
    {
        return $queue;
    }
}
