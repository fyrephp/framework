<?php
declare(strict_types=1);

namespace Fyre\Storage;

use Fyre\Core\Attributes\SensitiveProperty;
use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use InvalidArgumentException;

use function is_string;
use function is_subclass_of;
use function sprintf;

/**
 * Manages named storage configurations and shared handlers.
 */
class StorageManager
{
    use DebugTrait;
    use MacroTrait;

    public const DEFAULT = 'default';

    /**
     * @var array<string, array<string, mixed>>
     */
    #[SensitiveProperty]
    protected array $config = [];

    /**
     * @var array<string, Storage>
     */
    protected array $instances = [];

    /**
     * Constructs a StorageManager.
     *
     * @param Container $container The Container.
     * @param Config $config The Config.
     */
    public function __construct(
        protected Container $container,
        Config $config
    ) {
        $handlers = $config->get('Storage', []);

        foreach ($handlers as $key => $options) {
            $this->setConfig($key, $options);
        }
    }

    /**
     * Builds a handler.
     *
     * @param array<string, mixed> $options The options for the handler.
     * @return Storage The Storage instance.
     *
     * @throws InvalidArgumentException If the handler is not valid.
     */
    public function build(array $options = []): Storage
    {
        if (
            !isset($options['className']) ||
            !is_string($options['className']) ||
            !is_subclass_of($options['className'], Storage::class)
        ) {
            throw new InvalidArgumentException(sprintf(
                'Storage `%s` must extend `%s`.',
                is_string($options['className'] ?? null) ? $options['className'] : '',
                Storage::class
            ));
        }

        /** @var class-string<Storage> $className */
        $className = $options['className'];

        return $this->container->build($className, ['options' => $options]);
    }

    /**
     * Clears all instances and configs.
     */
    public function clear(): void
    {
        $this->config = [];
        $this->instances = [];
    }

    /**
     * Returns the handler config.
     *
     * @param string|null $key The config key.
     * @return array<string, mixed>|null The config array, or a single config when `$key` is supplied.
     */
    public function getConfig(string|null $key = null): array|null
    {
        if ($key === null) {
            return $this->config;
        }

        return $this->config[$key] ?? null;
    }

    /**
     * Checks whether a config exists.
     *
     * @param string $key The config key.
     * @return bool Whether the config exists.
     */
    public function hasConfig(string $key = self::DEFAULT): bool
    {
        return isset($this->config[$key]);
    }

    /**
     * Checks whether a handler is loaded.
     *
     * @param string $key The config key.
     * @return bool Whether the handler is loaded.
     */
    public function isLoaded(string $key = self::DEFAULT): bool
    {
        return isset($this->instances[$key]);
    }

    /**
     * Sets handler config.
     *
     * @param string $key The config key.
     * @param array<string, mixed> $options The config options.
     * @return static The StorageManager instance.
     *
     * @throws InvalidArgumentException If the config already exists.
     */
    public function setConfig(string $key, array $options): static
    {
        if (isset($this->config[$key])) {
            throw new InvalidArgumentException(sprintf(
                'Storage config `%s` already exists.',
                $key
            ));
        }

        $this->config[$key] = $options;

        return $this;
    }

    /**
     * Unloads a handler.
     *
     * @param string $key The config key.
     * @return static The StorageManager instance.
     */
    public function unload(string $key = self::DEFAULT): static
    {
        unset($this->instances[$key], $this->config[$key]);

        return $this;
    }

    /**
     * Loads a shared handler instance.
     *
     * @param string $key The config key.
     * @return Storage The Storage instance.
     *
     * @throws InvalidArgumentException If the storage config is not valid.
     */
    public function use(string $key = self::DEFAULT): Storage
    {
        if (!$this->hasConfig($key)) {
            throw new InvalidArgumentException(sprintf(
                'Storage config `%s` does not exist.',
                $key
            ));
        }

        return $this->instances[$key] ??= $this->build($this->config[$key]);
    }
}
