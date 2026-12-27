# Plugins

Use a plugin to register the services and resources a package provides. Installing the package makes its classes available. Each application chooses which plugins to enable.

## Table of Contents

- [Enable a plugin](#enable-a-plugin)
- [Write a plugin](#write-a-plugin)
- [Mount routes](#mount-routes)
- [Package layout](#package-layout)
- [Templates and translations](#templates-and-translations)
- [Discovery and overrides](#discovery-and-overrides)
- [Related](#related)

## Enable a plugin

Register plugins at the start of `Application::boot()` so the HTTP entry point, console and queue workers use the same packages.

```php
namespace App;

use Acme\Blog\BlogPlugin;
use Fyre\Core\Engine;

class Application extends Engine
{
    public function boot(): void
    {
        $this->addPlugin(BlogPlugin::class);
    }
}
```

Adding the same class again has no effect. Two different plugin classes must have unique names. Plugins use [`afterResolving()`](container.md#configure-resolved-services) to update existing services in place and configure other services when the application first resolves them.

Register plugins before using models or policies they supply. Instances already returned by a registry keep their original class.

## Write a plugin

Map `Acme\Blog\` to `src/` in the package's Composer PSR-4 configuration. The application's [Loader](loader.md) needs the Composer mappings for namespace discovery.

Register each resource explicitly in `boot()`. The base plugin registers no namespaces or resource paths. For example, a blog package can provide a feed service, templates, translations and migrations through `src/BlogPlugin.php`.

```php
namespace Acme\Blog;

use Fyre\Core\Engine;
use Fyre\Core\Lang;
use Fyre\Core\Plugin;
use Fyre\DB\Migration\MigrationRunner;
use Fyre\Utility\Path;
use Fyre\View\TemplateLocator;
use Override;

class BlogPlugin extends Plugin
{
    #[Override]
    public function boot(Engine $app): void
    {
        $app
            ->singleton(Feed::class)
            ->afterResolving(
                TemplateLocator::class,
                function(TemplateLocator $templates): void {
                    $templates->addPath(Path::join($this->getPath(), 'templates'), namespace: $this->getName());
                }
            )
            ->afterResolving(
                Lang::class,
                function(Lang $lang): void {
                    $lang->addPath(Path::join($this->getPath(), 'lang'), namespace: $this->getName());
                }
            )
            ->afterResolving(
                MigrationRunner::class,
                function(MigrationRunner $runner): void {
                    $runner->addPluginNamespace($this->getName(), $this->getNamespace().'\Migrations');
                }
            );
    }
}
```

Omit any callbacks the package does not need.

If `boot()` throws, the registry removes the plugin and propagates the exception. Bindings and callbacks already registered by `boot()` remain in place, so the registry rejects further registrations. Create a new application instance before retrying.

The shared `PluginRegistry` exposes `has('Blog')`, `use('Blog')` and `all()` for checking registration, retrieving the plugin instance and listing plugins in registration order.

## Mount routes

Enabling a plugin leaves its HTTP routes private until the application mounts them. Write routes relative to the mount point in the package's `config/routes.php`.

```php
use Acme\Blog\Feed;

$router->get(
    'feed',
    static fn(Feed $feed): string => $feed->render(),
    as: 'feed'
);
```

In the application's `config/routes.php`, mount the plugin where its routes should appear in matching order.

```php
$router->plugin('Blog');
```

This exposes `GET /blog/feed` as `blog.feed`. The path and alias prefixes default to the plugin name in kebab case and that name followed by a dot. Use `prefix: '/'` to mount at the root. Changing the path keeps the alias stable. Set `as: 'news.'` to change the alias prefix.

To restrict the same routes to administrators, mount them inside a [route group](../routing/router.md#route-groups) instead.

```php
use Fyre\Router\Router;

$router->group(
    static function(Router $router): void {
        $router->plugin('Blog', prefix: 'articles');
    },
    prefix: 'admin',
    middleware: ['auth'],
    as: 'admin.'
);
```

This exposes `GET /admin/articles/feed` as `admin.blog.feed` with the group's middleware. Give each mount a unique alias prefix when mounting a plugin more than once.

Override `Plugin::routes(Router $router)` to define routes in PHP directly. The default implementation loads the package's `config/routes.php` if present. A route file can also use [route discovery](../routing/route-discovery.md).

```php
$router->discoverRoutes([
    'Acme\Blog\Controllers',
]);
```

Discovery can expose public methods without a route attribute. Limit discovery to controllers intended for HTTP access.

## Package layout

`getNamespace()` defaults to the plugin class namespace. `getPath()` defaults to the directory above `src/`. The following table pairs common package directories with the service you can configure in `boot()`.

| Package directory | Service or method |
| --- | --- |
| `config/routes.php` | `Router::plugin()` |
| `src/Commands/` | `CommandRunner` |
| `src/Migrations/` | `MigrationRunner` |
| `src/Seeders/` | `SeederRunner` |
| `src/Models/` and `src/Entities/` | `ModelRegistry` and `EntityLocator` |
| `src/Policies/` | `PolicyRegistry` |
| `src/Cells/` and `src/Helpers/` | `CellRegistry` and `HelperRegistry` |
| `templates/` | `TemplateLocator` |
| `lang/` | `Lang` |

For example, add this callback in `boot()` to provide console commands. The same pattern works for the other services that use `addNamespace()`.

```php
use Fyre\Console\CommandRunner;

$app->afterResolving(CommandRunner::class, function(CommandRunner $commands): void {
    $commands->addNamespace($this->getNamespace().'\Commands');
});
```

For a different layout, override the protected `$namespace` and `$path` properties on the plugin. For example, a plugin class directly in the package root can set `$path` to `__DIR__`. The namespace must match the package's autoload mapping.

## Templates and translations

`BlogPlugin::getName()` returns `Blog` by default. The name comes from the short class name with the trailing `Plugin` removed. Override the protected `$name` property to choose a different name. Start with a letter or underscore, then use letters, digits, underscores or hyphens.

Use the plugin name followed by `::` to select its resources. A regular lookup such as `$view->render('posts/index')` only searches application paths.

```php
$html = $view->render('Blog::posts/index');
$title = __('Blog::Posts.title');
```

| Resource | Package file | Application override |
| --- | --- | --- |
| `Blog::posts/index` | `templates/posts/index.php` | `templates/plugins/Blog/posts/index.php` |
| `Blog::Posts.title` | `lang/en/Posts.php` | `lang/en/plugins/Blog/Posts.php` |

The application template replaces the package template. Translations merge by key for each locale, so the application can replace just the title. The usual [locale fallback](lang.md#locale-fallback) still applies.

Specify the name on each layout, element or cell template that belongs to the plugin. For example, use `$view->element('Blog::summary')` to load `templates/elements/summary.php` from the plugin. File generators continue to use the application paths.

## Discovery and overrides

- Application models, entities, policies, helpers, cells and seeders take precedence over plugins. Plugins are searched in registration order.
- Use distinct [command aliases](../console/commands.md) such as `blog:publish`. Later discoveries replace earlier commands with the same alias.
- [Plugin migrations](../database/migrations.md#plugin-migrations) have separate histories and batches. Preview them with `db:migrate --plugin=Blog --dry-run`. Keep the plugin name stable across releases.

## Related

- [Engine](engine.md)
- [Template paths and lookup](../view/templates.md#template-paths-and-lookup)
- [Language files](lang.md)
