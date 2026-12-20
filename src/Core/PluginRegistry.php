<?php
declare(strict_types=1);

namespace Fyre\Core;

use Fyre\Core\Traits\DebugTrait;
use InvalidArgumentException;
use Throwable;

use function array_any;
use function is_subclass_of;
use function preg_match;
use function sprintf;
use function strcasecmp;
use function strtolower;

/**
 * Registers application plugins and resolves them by name.
 */
class PluginRegistry
{
    use DebugTrait;

    /**
     * @var array<string, true>
     */
    protected array $classes = [];

    /**
     * @var array<string, Plugin>
     */
    protected array $plugins = [];

    /**
     * Constructs a PluginRegistry.
     *
     * @param Engine $app The application.
     */
    public function __construct(
        protected Engine $app
    ) {}

    /**
     * Boots and registers a plugin once per application.
     *
     * @param class-string<Plugin> $className The plugin class name.
     * @return static The PluginRegistry instance.
     *
     * @throws InvalidArgumentException If the plugin class or name is invalid or the name is taken.
     */
    public function add(string $className): static
    {
        $key = Loader::normalizeClass($className) |> strtolower(...);

        if (isset($this->classes[$key])) {
            return $this;
        }

        if (!is_subclass_of($className, Plugin::class)) {
            throw new InvalidArgumentException(sprintf(
                'Class `%s` is not a valid plugin.',
                $className
            ));
        }

        $plugin = $this->app->build($className);
        $name = $plugin->getName();

        if (!preg_match('/\A[A-Za-z_][\w-]*\z/', $name)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid plugin name `%s`.',
                $name
            ));
        }

        $duplicate = array_any(
            $this->plugins,
            static fn(Plugin $registered): bool => strcasecmp($registered->getName(), $name) === 0
        );

        if ($duplicate) {
            throw new InvalidArgumentException(sprintf(
                'Plugin name `%s` is already in use.',
                $name
            ));
        }

        $this->classes[$key] = true;
        $this->plugins[$name] = $plugin;

        try {
            $plugin->boot($this->app);
        } catch (Throwable $e) {
            unset($this->classes[$key], $this->plugins[$name]);

            throw $e;
        }

        return $this;
    }

    /**
     * Returns the registered plugins in registration order.
     *
     * @return array<string, Plugin> The plugins.
     */
    public function all(): array
    {
        return $this->plugins;
    }

    /**
     * Checks whether a plugin is registered.
     *
     * @param string $name The plugin name.
     * @return bool Whether the plugin is registered.
     */
    public function has(string $name): bool
    {
        return isset($this->plugins[$name]);
    }

    /**
     * Returns a registered plugin.
     *
     * @param string $name The plugin name.
     * @return Plugin The plugin.
     *
     * @throws InvalidArgumentException If the plugin is not registered.
     */
    public function use(string $name): Plugin
    {
        return $this->plugins[$name] ?? throw new InvalidArgumentException(sprintf(
            'Plugin `%s` is not registered.',
            $name
        ));
    }
}
