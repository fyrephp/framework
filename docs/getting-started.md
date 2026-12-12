# Getting Started

The [FyrePHP application skeleton](https://github.com/fyrephp/app) includes HTTP and CLI entry points, configuration, and a welcome page. Use it to start a new application, or install `fyre/framework` separately to use individual components.

## Table of Contents

- [Start here](#start-here)
- [Requirements](#requirements)
- [Installation](#installation)
  - [Create an application](#create-an-application)
  - [Add your first route](#add-your-first-route)
  - [Install the framework separately](#install-the-framework-separately)
- [Application bootstrap](#application-bootstrap)
- [Hello world application](#hello-world-application)
  - [Standalone bootstrap](#standalone-bootstrap)
  - [HTTP front controller](#http-front-controller)
  - [CLI entry point](#cli-entry-point)
- [Web-server configuration](#web-server-configuration)
- [Next steps](#next-steps)

## Start here

Check the [requirements](#requirements), then [create an application](#create-an-application). If you prefer to write your own bootstrap and entry points, follow the standalone [Hello world application](#hello-world-application).

## Requirements

FyreFramework requires:

- PHP 8.6 or later
- `ext-intl`
- `ext-mbstring`
- `ext-sodium`

Database connections also require `ext-pdo` and the matching PDO driver, such as `ext-pdo_mysql`, `ext-pdo_pgsql`, or `ext-pdo_sqlite`.

Some features require additional extensions:

- `ext-curl` for HTTP client requests
- `ext-exif` for EXIF orientation detection during image manipulation
- `ext-fileinfo` for MIME type detection
- `ext-gd` for image manipulation
- `ext-memcached` for the Memcached cache handler
- `ext-openssl` for the OpenSSL encryption handler
- `ext-pcntl` for queue workers and asynchronous promises
- `ext-posix` for asynchronous promises
- `ext-redis` for Redis cache and queue handlers
- `ext-sockets` for asynchronous promises

The framework has no third-party runtime dependencies beyond PSR interfaces (`psr/*`).

## Installation

### Create an application

Run these commands in the directory where you want to create `my-app`.

```bash
composer create-project fyre/app my-app
cd my-app
cp config/.env.example config/.env
./bin/fyre server
```

Open <http://localhost:8000> to see the welcome page. The page runs without a database, Redis, or SMTP. To use another port, run `./bin/fyre server -p 8080`.

Run other commands from the application root in a separate terminal. For example, `./bin/fyre` lists the available [console commands](console/commands.md).

### Add your first route

Add a route to `config/routes.php` below the existing home route.

```php
$router->get('/hello', static fn(): string => 'Hello, world!', as: 'hello');
```

Visit <http://localhost:8000/hello>. To change the home page, edit `templates/welcome.php`. Put application classes under `app/` using the `App` namespace.

### Install the framework separately

To use the framework in an existing Composer project, run this command from the project root.

```bash
composer require fyre/framework
```

Composer loads the framework classes and helpers. Your project supplies its own configuration and entry points.

## Application bootstrap

The skeleton uses the same application instance throughout each request or command.

1. `autoload.php` loads Composer, defines directory constants, and shares an instance of `App\Application`.
2. `config/bootstrap.php` reads [environment variables](core/config.md#environment-variables), loads `config/app.php`, registers the error handler, and sets the locale, time zone, and character encoding.
3. `public/index.php` and `bin/fyre.php` call `Application::boot()` before handling the request or command. The [test bootstrap](testing/configuration.md) applies test settings before calling `boot()`.

Add initialization code to `boot()` and configure the HTTP middleware queue in `app/Application.php`. The router loads `config/routes.php` when first resolved.

## Hello world application

This standalone example starts in an empty `my-app/` directory. Skip it if you installed `fyre/app`. Run `composer require fyre/framework`, then create the three files shown alongside `vendor/`.

```text
my-app/
├── bin/
│   └── fyre
├── public/
│   └── index.php
├── bootstrap.php
└── vendor/
```

### Standalone bootstrap

Create `bootstrap.php` in the application root. It loads Composer, configures the HTTP middleware queue, and shares the application instance with the framework helpers:

```php
<?php
declare(strict_types=1);

use Fyre\Core\Engine;
use Fyre\Core\Loader;
use Fyre\Http\MiddlewareQueue;

$composer = require __DIR__.'/vendor/autoload.php';

final class Application extends Engine
{
    #[Override]
    public function middleware(MiddlewareQueue $queue): MiddlewareQueue
    {
        return $queue
            ->add('error')
            ->add('router')
            ->add('bindings');
    }
}

$loader = new Loader()
    ->addClassMap($composer->getClassMap())
    ->addNamespaces($composer->getPrefixesPsr4())
    ->register();

$app = new Application($loader);
Application::setInstance($app);

return $app;
```

### HTTP front controller

Create `public/index.php`. This registers a route, builds the current request, runs it through middleware and routing, then emits the resulting response:

```php
<?php
declare(strict_types=1);

use Fyre\Core\Engine;
use Fyre\Http\RequestHandler;
use Fyre\Http\ResponseEmitter;
use Fyre\Router\RouteHandler;
use Fyre\Router\Router;
use Psr\Http\Message\ServerRequestInterface;

/** @var Engine $app */
$app = require dirname(__DIR__).'/bootstrap.php';

$app->use(Router::class)->get(
    '/',
    static fn(): string => 'Hello, world!'
);

$handler = $app->use(RequestHandler::class, [
    'fallbackHandler' => $app->use(RouteHandler::class),
]);
$response = $handler->handle($app->use(ServerRequestInterface::class));
$request = $app->use(ServerRequestInterface::class);

$app->use(ResponseEmitter::class)->emit($response, $request);
```

Run the application with PHP's development server, then open <http://127.0.0.1:8080>:

```bash
php -S 127.0.0.1:8080 -t public public/index.php
```

### CLI entry point

Create `bin/fyre` to run framework commands. The `server` shortcut belongs to the application skeleton. For this standalone example, use the PHP development server shown above.

```php
#!/usr/bin/env php
<?php
declare(strict_types=1);

use Fyre\Console\CommandRunner;
use Fyre\Core\Engine;

/** @var Engine $app */
$app = require dirname(__DIR__).'/bootstrap.php';

exit($app->use(CommandRunner::class)->handle($argv));
```

Make it executable and run it without arguments to list the available commands:

```bash
chmod +x bin/fyre
./bin/fyre
```

## Web-server configuration

In production, set the document root to `public`. The skeleton includes `public/.htaccess`. For a standalone application using Apache with `mod_rewrite`, create that file with the following rules.

```apache
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [QSA,L]
```

For Nginx, route requests for missing files to the front controller and adjust `fastcgi_pass` for the installed PHP-FPM service:

```nginx
root /path/to/my-app/public;
index index.php;

location / {
    try_files $uri $uri/ /index.php?$query_string;
}

location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}
```

For production configuration, storage, migrations, security, workers, and health checks, see
[Deployment](deployment.md).

## Next steps

Continue with the area that matches what you are building:

- [Engine](core/engine.md) - configure the application services provided by the default engine
- [Config](core/config.md) - define and load application configuration
- [HTTP Middleware](http/middleware.md) - assemble the HTTP request pipeline
- [Routing](routing/index.md) - define routes and dispatch request handlers
- [Controllers](routing/controllers.md) - organize route actions with dependency injection, responses, and views
- [Deployment](deployment.md) - prepare an application release for production
- [Console](console/index.md) - build and run console commands
- [Database](database/index.md) - configure connections and build queries
- [ORM](orm/index.md) - work with models, entities, and relationships
- [Testing](testing/index.md) - test framework-powered application code
