# FyreFramework

[![CI](https://github.com/fyrephp/framework/actions/workflows/ci.yml/badge.svg)](https://github.com/fyrephp/framework/actions/workflows/ci.yml)
[![Codecov](https://codecov.io/github/fyrephp/framework/branch/main/graph/badge.svg)](https://app.codecov.io/github/fyrephp/framework)
[![Packagist Version](https://img.shields.io/packagist/v/fyre/framework.svg)](https://packagist.org/packages/fyre/framework)
[![Packagist Downloads](https://img.shields.io/packagist/dt/fyre/framework.svg)](https://packagist.org/packages/fyre/framework)
[![GitHub License](https://img.shields.io/github/license/fyrephp/framework.svg)](LICENSE)

Use FyreFramework to build HTTP applications and CLI tools with routing, ORM, views, caching, queues, and other focused components.

Start a new application with the [FyrePHP application skeleton](https://github.com/fyrephp/app) or install `fyre/framework` in an existing Composer project.

## Table of Contents

- [Start here](#start-here)
- [Requirements](#requirements)
- [Installation](#installation)
- [Application bootstrap](#application-bootstrap)
- [Documentation](#documentation)
- [Release and support](#release-and-support)
- [Repository development](#repository-development)
- [License](#license)

## Start here

- **Create an application**: follow [Installation](#installation).
- **Build around the default application services**: see [Application bootstrap](#application-bootstrap).
- **Organize route actions**: see [Controllers](docs/routing/controllers.md).
- **Prepare for production**: follow the [Deployment guide](docs/deployment.md).
- **Use a specific subsystem**: browse the [documentation](#documentation).

## Requirements

- PHP >= 8.6
- Required PHP extensions: `ext-intl`, `ext-mbstring`, `ext-sodium`
- For database connections: `ext-pdo` plus the matching PDO driver such as `ext-pdo_mysql`, `ext-pdo_pgsql`, or `ext-pdo_sqlite`

Optional (depending on the parts you use):

- `ext-curl` (HTTP client requests)
- `ext-exif` (EXIF orientation detection for image manipulation)
- `ext-fileinfo` (MIME type detection)
- `ext-gd` (image manipulation)
- `ext-memcached` (Memcached cache)
- `ext-openssl` (OpenSSL encryption handler)
- `ext-pcntl` (queue workers and async promises)
- `ext-posix` (async promises)
- `ext-redis` (Redis cache and queue handlers)
- `ext-sockets` (async promises)

Fyre has no third-party runtime dependencies beyond PSR interfaces (`psr/*`).

## Installation

For a new application, install `fyre/app` and start the development server.

```bash
composer create-project fyre/app my-app
cd my-app
cp config/.env.example config/.env
./bin/fyre server
```

Open <http://localhost:8000> to see the welcome page. See [Getting Started](docs/getting-started.md) for the project layout and your first route.

To add the framework to an existing Composer project, run `composer require fyre/framework`.

## Application bootstrap

The skeleton shares one bootstrap between HTTP requests and console commands. Configure services in `config/app.php`, customize middleware in `app/Application.php`, and register routes in `config/routes.php`.

To build your own entry points, follow the standalone [Hello world application](docs/getting-started.md#hello-world-application).

## Documentation

Start with [Getting Started](docs/getting-started.md), use [Deployment](docs/deployment.md) when
preparing for production, or browse the [documentation index](docs/index.md). You can also jump
directly to the area you need:

- **Core services**: [Core](docs/core/index.md) → [Engine](docs/core/engine.md) → [Container](docs/core/container.md)
- **HTTP applications**: [HTTP](docs/http/index.md) → [Routing](docs/routing/index.md) → [Controllers](docs/routing/controllers.md)
- **Data and persistence**: [Database](docs/database/index.md) → [ORM](docs/orm/index.md)
- **Auth and security**: [Auth](docs/auth/index.md), [Security](docs/security/index.md)
- **Shared services**: [Events](docs/events/index.md), [Logging](docs/logging/index.md), [Mail](docs/mail/index.md), [Cache](docs/cache/index.md), [Queue](docs/queue/index.md), [File storage](docs/storage/index.md)
- **Rendering and forms**: [View](docs/view/index.md), [Form](docs/form/index.md)
- **Tooling and tests**: [Console](docs/console/index.md), [Testing](docs/testing/index.md), [Utilities](docs/utilities/index.md)

## Release and support

- [Changelog](CHANGELOG.md) - user-visible changes, deprecations, and breaking changes
- [Security Policy](SECURITY.md) - supported releases and private vulnerability reporting
- [API Stability](docs/stability.md) - public API, internal symbols, and compatibility guarantees

## Repository development

To work on the framework itself, follow [Contributing](docs/contributing/index.md) for setup, code style, static analysis, and the PHPUnit suites.

## License

FyreFramework is released under the [MIT License](LICENSE).
