<?php
declare(strict_types=1);

namespace Fyre\Core;

use Fyre\Core\Traits\DebugTrait;
use Fyre\Router\Router;
use Fyre\Utility\Path;
use InvalidArgumentException;
use ReflectionClass;

use function dirname;
use function is_file;
use function preg_match;
use function preg_replace;
use function sprintf;

/**
 * Provides hooks for registering package services and routes.
 */
abstract class Plugin
{
    use DebugTrait;

    protected string $name;

    protected string $namespace;

    protected string $path;

    /**
     * Validates a plugin name.
     *
     * @internal
     *
     * @param string $name The plugin name.
     *
     * @throws InvalidArgumentException If the plugin name is invalid.
     */
    public static function validateName(string $name): void
    {
        if (!preg_match('/\A[A-Za-z_][\w-]*\z/', $name)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid plugin name `%s`.',
                $name
            ));
        }
    }

    /**
     * Registers services when the plugin is added.
     *
     * @param Engine $app The application.
     */
    public function boot(Engine $app): void {}

    /**
     * Returns the plugin name used for routes, resources and migrations.
     *
     * @return string The plugin name.
     */
    public function getName(): string
    {
        return $this->name ??= (string) (new ReflectionClass($this)->getShortName()
            |> preg_replace('/(.+)Plugin\z/', '$1', ?));
    }

    /**
     * Returns the namespace containing the plugin classes.
     *
     * @return string The plugin namespace.
     */
    public function getNamespace(): string
    {
        return $this->namespace ??= new ReflectionClass($this)->getNamespaceName();
    }

    /**
     * Returns the package directory containing src, templates and lang.
     *
     * @return string The plugin path.
     */
    public function getPath(): string
    {
        return $this->path ??= (string) new ReflectionClass($this)->getFileName()
            |> dirname(?, 2);
    }

    /**
     * Loads the plugin routes inside the current route group.
     *
     * @param Router $router The Router.
     */
    public function routes(Router $router): void
    {
        $routesPath = $this->getPath() |> Path::join(?, 'config', 'routes.php');

        if (is_file($routesPath)) {
            require $routesPath;
        }
    }
}
