# Engine

Extend `Fyre\Core\Engine` to use the default services, middleware aliases, and discovery paths. Because `Engine` extends [Container](container.md), you can also register your own services and resolve dependencies through the application instance.

## Table of Contents

- [Start here](#start-here)
- [What Engine gives you](#what-engine-gives-you)
- [Creating and sharing the application instance](#creating-and-sharing-the-application-instance)
- [Using the `app()` helper](#using-the-app-helper)
- [Shared services](#shared-services)
- [Common services available by default](#common-services-available-by-default)
- [Behavior notes](#behavior-notes)
- [Related](#related)

## Start here

In the [application skeleton](../getting-started.md#application-bootstrap), edit `app/Application.php` to register your own services in `boot()` or change the HTTP middleware in `middleware()`. This example binds the default logger to `LoggerInterface`.

```php
namespace App;

use Fyre\Core\Engine;
use Fyre\Http\MiddlewareQueue;
use Fyre\Log\LogManager;
use Override;
use Psr\Log\LoggerInterface;

class Application extends Engine
{
    public function boot(): void
    {
        $this->singleton(
            LoggerInterface::class,
            static fn(LogManager $logs): LoggerInterface => $logs->use()
        );
    }

    #[Override]
    public function middleware(MiddlewareQueue $queue): MiddlewareQueue
    {
        return $queue
            ->add('error')
            ->add('router')
            ->add('bindings');
    }
}
```

The skeleton loads `config/app.php` before calling `boot()`. If you define your own entry points, call `boot()` explicitly. `Engine` does not call it automatically.

## What Engine gives you

On top of the normal container features, `Engine` gives you a ready-to-use application baseline:

- default middleware aliases and a middleware queue you can customize through `middleware()`
- common managers, registries, and framework services already registered in the container
- namespace and path defaults for discovery features such as commands, models, policies, templates, and migrations
- automatic route loading from `CONFIG/routes.php` when `CONFIG` is defined and the file exists
- automatic [task registration](../console/scheduling.md) from `CONFIG/schedule.php` when `Schedule` is first resolved and the file exists

Use `addPlugin()` in `boot()` to enable [plugins](plugins.md) for the application. Mount their HTTP routes explicitly with `Router::plugin()` in `config/routes.php`.

## Creating and sharing the application instance

The skeleton creates and shares the application in `autoload.php`. From an entry point in `public/` or `bin/`, load that file and run the boot method through the container.

```php
$app = require dirname(__DIR__).'/autoload.php';

$app->call([$app, 'boot']);
```

For a project without the skeleton, see the [standalone bootstrap](../getting-started.md#standalone-bootstrap) for how to set up `Loader` and call `Application::setInstance()`.

Sharing the instance early matters because helpers such as `app()`, `config()`, and `view()` resolve services from that shared application object.

## Using the `app()` helper

`app()` is the shortcut for working with the shared application instance.

- `app()` returns the shared engine instance
- `app(SomeClass::class)` resolves a service from the engine

```php
use Fyre\Core\Config;

$app = app();
$config = app(Config::class);
```

For more helper examples, see [Helpers](helpers.md).

## Shared services

`Engine` uses the container's shared-service lifetimes in two practical ways:

- **Singleton** services are shared for the life of the application instance.
- **Scoped** services are shared until you call `clearScoped()`, which is useful in long-running processes such as workers or some tests.

In a long-running process, clear scoped services between requests or jobs.

```php
$app->clearScoped();
```

For the lower-level lifetime rules, see [Container](container.md).

## Common services available by default

`Engine` pre-registers the services most applications reach for directly. Common examples include:

- **Core services**: `Config`, `Lang`, `ErrorHandler`, `Loader`, `Make`
- **HTTP runtime**: `ServerRequest`, `MiddlewareQueue`, `MiddlewareRegistry`, `Session`
- **Auth and security**: `Auth`, `Identifier`, `PolicyRegistry`, `CsrfProtection`, `ContentSecurityPolicy`, `EncryptionManager`
- **Data access**: `ConnectionManager`, `MigrationRunner`, `SeederRunner`, `SchemaRegistry`, `TypeParser`, `ModelRegistry`, `EntityLocator`
- **Application services**: `CacheManager`, `LogManager`, `MailManager`, `QueueManager`, `StorageManager`
- **Console and discovery**: `CommandRunner`, `Console`, `RouteLocator`
- **View and utility services**: `Router`, `TemplateLocator`, `CellRegistry`, `HelperRegistry`, `FormBuilder`, `Formatter`, `HtmlHelper`, `Inflector`

Namespace and path defaults are also added for the usual application locations, including `App\Commands`, `App\Models`, `App\Policies`, `App\Entities`, `App\Cells`, `App\Helpers`, `App\Seeders`, and the `TEMPLATES` path when that constant is defined.

## Behavior notes

- If you rely on loader-driven discovery features, set the shared application instance yourself instead of relying on lazy `getInstance()` creation.
- Shared services are cached only when you resolve them without manual constructor arguments.
- Override `middleware()` when you want to change the default application middleware queue.

## Related

- [Container](container.md)
- [Loader](loader.md)
- [Helpers](helpers.md)
- [HTTP Middleware](../http/middleware.md)
