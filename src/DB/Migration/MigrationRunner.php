<?php
declare(strict_types=1);

namespace Fyre\DB\Migration;

use DirectoryIterator;
use Fyre\Core\Container;
use Fyre\Core\Loader;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\NamespacesTrait;
use Fyre\DB\Connection;
use Fyre\DB\ConnectionManager;
use Fyre\DB\Exceptions\DbException;
use Fyre\DB\Forge\Forge;
use Fyre\DB\Forge\ForgeRegistry;
use Fyre\DB\Forge\Presets\LocksPreset;
use Fyre\DB\Forge\Presets\MigrationsPreset;
use Fyre\DB\Lock;
use InvalidArgumentException;
use ReflectionClass;
use RegexIterator;

use function array_any;
use function array_column;
use function array_diff_key;
use function array_flip;
use function array_keys;
use function array_replace;
use function in_array;
use function is_subclass_of;
use function ksort;
use function method_exists;
use function preg_match;
use function sprintf;
use function strcasecmp;
use function substr;

use const SORT_NATURAL;

/**
 * Runs migrations and updates migration history.
 *
 * Applies migrations in order and records execution to {@see MigrationHistory}.
 */
class MigrationRunner
{
    use DebugTrait;
    use NamespacesTrait;

    protected Connection|null $connection = null;

    /**
     * @var array<string, MigrationHistory>
     */
    protected array $histories = [];

    protected int $lastMigrationCount = 0;

    protected int $lockExpires = 300;

    /**
     * @var array<string, array<string, class-string<Migration>>>
     */
    protected array $migrations = [];

    /**
     * @var array<string, string[]>
     */
    protected array $pluginNamespaces = [];

    /**
     * Constructs a MigrationRunner.
     *
     * @param Container $container The Container.
     * @param Loader $loader The Loader.
     * @param ConnectionManager $connectionManager The ConnectionManager.
     * @param ForgeRegistry $forgeRegistry The ForgeRegistry.
     * @param LocksPreset $locksPreset The LocksPreset.
     */
    public function __construct(
        protected Container $container,
        protected Loader $loader,
        protected ConnectionManager $connectionManager,
        protected ForgeRegistry $forgeRegistry,
        protected LocksPreset $locksPreset
    ) {}

    /**
     * Registers a migration namespace with a separate plugin history.
     *
     * @param string $plugin The plugin name.
     * @param string $namespace The migration namespace.
     * @return static The MigrationRunner instance.
     *
     * @throws InvalidArgumentException If the plugin name is invalid or conflicts with another name.
     */
    public function addPluginNamespace(string $plugin, string $namespace): static
    {
        if (!preg_match('/\A[A-Za-z_][\w-]*\z/', $plugin)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid plugin name `%s`.',
                $plugin
            ));
        }

        // Some databases compare the plugin column case-insensitively.
        $duplicate = $this->getPluginNames()
            |> array_any(
                ?,
                static fn(string $name): bool => $name !== $plugin && strcasecmp($name, $plugin) === 0
            );

        if ($duplicate) {
            throw new InvalidArgumentException(sprintf(
                'Plugin name `%s` is already in use.',
                $plugin
            ));
        }

        $namespace = Loader::normalizeNamespace($namespace);
        $this->pluginNamespaces[$plugin] ??= [];

        if (!in_array($namespace, $this->pluginNamespaces[$plugin], true)) {
            $this->pluginNamespaces[$plugin][] = $namespace;
            unset($this->migrations[$plugin]);
        }

        return $this;
    }

    /**
     * Clears loaded migrations.
     */
    public function clear(): void
    {
        $this->clearNamespaces();

        $this->connection = null;
        $this->histories = [];
        $this->lastMigrationCount = 0;
        $this->pluginNamespaces = [];
    }

    /**
     * Returns the Connection.
     *
     * @return Connection The Connection instance.
     */
    public function getConnection(): Connection
    {
        return $this->connection ??= $this->connectionManager->use();
    }

    /**
     * Returns the Forge.
     *
     * @return Forge The Forge instance.
     */
    public function getForge(): Forge
    {
        return $this->getConnection() |> $this->forgeRegistry->use(...);
    }

    /**
     * Returns the MigrationHistory.
     *
     * @param string|null $plugin The plugin name, or null for the application.
     * @return MigrationHistory The MigrationHistory instance.
     *
     * @throws InvalidArgumentException If the plugin has no registered migration namespace.
     */
    public function getHistory(string|null $plugin = null): MigrationHistory
    {
        $key = $this->getPluginKey($plugin);

        return $this->histories[$key] ??= $this->container->build(MigrationHistory::class, [
            'connection' => $this->getConnection(),
            'plugin' => $key,
        ]);
    }

    /**
     * Returns the number of migrations executed by the last migrate or rollback operation.
     *
     * @return int The migration count.
     */
    public function getLastMigrationCount(): int
    {
        return $this->lastMigrationCount;
    }

    /**
     * Returns all migrations.
     *
     * @param string|null $plugin The plugin name, or null for the application.
     * @return array<string, class-string<Migration>> The migrations.
     *
     * @throws InvalidArgumentException If the plugin has no registered migration namespace.
     */
    public function getMigrations(string|null $plugin = null): array
    {
        $key = $this->getPluginKey($plugin);
        $namespaces = $plugin === null ? $this->namespaces : $this->pluginNamespaces[$plugin];

        return $this->migrations[$key] ??= $this->findMigrations($namespaces);
    }

    /**
     * Returns pending migrations.
     *
     * @param string|null $plugin The plugin name, or null for the application.
     * @return array<string, class-string<Migration>> The pending migrations.
     *
     * @throws InvalidArgumentException If the plugin has no registered migration namespace.
     */
    public function getPendingMigrations(string|null $plugin = null): array
    {
        return $this->getHistory($plugin)->all()
            |> array_column(?, 'migration')
            |> array_flip(...)
            |> array_diff_key($this->getMigrations($plugin), ?);
    }

    /**
     * Returns the registered plugin names in migration order.
     *
     * @return string[] The plugin names.
     */
    public function getPluginNames(): array
    {
        return array_keys($this->pluginNamespaces);
    }

    /**
     * Returns migrations to rollback.
     *
     * @param int|null $batches The number of batches to rollback.
     * @param int|null $steps The number of steps to rollback.
     * @param string|null $plugin The plugin name, or null for the application.
     * @return array<string, class-string<Migration>> The migrations to rollback.
     *
     * @throws DbException If a recorded migration implementation cannot be found.
     * @throws InvalidArgumentException If the plugin has no registered migration namespace.
     */
    public function getRollbackMigrations(
        int|null $batches = 1,
        int|null $steps = null,
        string|null $plugin = null
    ): array {
        $migrations = $this->getMigrations($plugin);
        $rollbackMigrations = [];

        $ranMigrations = $this->getHistory($plugin)->all();
        $lastBatch = null;

        foreach ($ranMigrations as $data) {
            if ($batches !== null && $data['batch'] !== $lastBatch && $batches-- <= 0) {
                break;
            }

            if ($steps !== null && $steps-- <= 0) {
                break;
            }

            $migrationName = $data['migration'];
            $lastBatch = $data['batch'];

            if (!isset($migrations[$migrationName])) {
                throw new DbException(sprintf(
                    'Migration implementation `%s` could not be found.',
                    $migrationName
                ));
            }

            $rollbackMigrations[$migrationName] = $migrations[$migrationName];
        }

        return $rollbackMigrations;
    }

    /**
     * Returns the migration status.
     *
     * @param string|null $plugin The plugin name, or null for the application.
     * @return array<array{migration: string, status: 'down'|'missing'|'up', batch: int|null}> The migration status.
     *
     * @throws InvalidArgumentException If the plugin has no registered migration namespace.
     */
    public function getStatus(string|null $plugin = null): array
    {
        $migrations = $this->getMigrations($plugin);
        $ranMigrationsByName = $this->getHistory($plugin)->all()
            |> array_column(?, null, 'migration');

        $allMigrations = array_replace($migrations, $ranMigrationsByName);

        ksort($allMigrations, SORT_NATURAL);

        $status = [];

        foreach ($allMigrations as $migrationName => $_) {
            $status[] = [
                'migration' => $migrationName,
                'status' => match (true) {
                    !isset($ranMigrationsByName[$migrationName]) => 'down',
                    isset($migrations[$migrationName]) => 'up',
                    default => 'missing',
                },
                'batch' => $ranMigrationsByName[$migrationName]['batch'] ?? null,
            ];
        }

        return $status;
    }

    /**
     * Migrates to the latest version.
     *
     * Executes migrations selected by {@see MigrationRunner::getPendingMigrations()}.
     * Migrations are instantiated with the current {@see Forge} and `up()` is called when
     * present.
     *
     * Note: Migrations are not automatically wrapped in a transaction.
     *
     * @param string|null $plugin The plugin name, or null for the application.
     * @return static The MigrationRunner instance.
     *
     * @throws DbException If the migration lock cannot be acquired or is lost.
     * @throws InvalidArgumentException If the plugin has no registered migration namespace.
     */
    public function migrate(string|null $plugin = null): static
    {
        $this->lastMigrationCount = 0;

        $history = $this->getHistory($plugin);

        $this->locksPreset->check($this->getConnection());

        $lock = $this->buildLock();

        if (!$lock->acquire()) {
            throw new DbException('Migration lock could not be acquired.');
        }

        try {
            $history->checkTable();

            $batch = $history->getNextBatch();

            $pendingMigrations = $this->getPendingMigrations($plugin);

            if ($pendingMigrations !== [] && !$lock->refresh()) {
                throw new DbException('Migration lock was lost.');
            }

            foreach ($pendingMigrations as $migrationName => $className) {
                $migration = $this->container->build($className, ['forge' => $this->getForge()]);

                if (method_exists($migration, 'up')) {
                    $this->container->call([$migration, 'up']);
                }

                $history->add($migrationName, $batch);

                $this->lastMigrationCount++;

                if (!$lock->refresh()) {
                    throw new DbException('Migration lock was lost.');
                }
            }
        } finally {
            $lock->release();
        }

        return $this;
    }

    /**
     * Rolls back to a previous version.
     *
     * Executes migrations selected by {@see MigrationRunner::getRollbackMigrations()} in
     * reverse history order (latest first). For each migration, `down()` is called when
     * present, and the migration is removed from history.
     *
     * @param int|null $batches The number of batches to rollback.
     * @param int|null $steps The number of steps to rollback.
     * @param string|null $plugin The plugin name, or null for the application.
     * @return static The MigrationRunner instance.
     *
     * @throws DbException If a recorded migration implementation cannot be found, or the
     *                     migration lock cannot be acquired or is lost.
     * @throws InvalidArgumentException If the plugin has no registered migration namespace.
     */
    public function rollback(
        int|null $batches = 1,
        int|null $steps = null,
        string|null $plugin = null
    ): static {
        $this->lastMigrationCount = 0;

        $history = $this->getHistory($plugin);

        $this->locksPreset->check($this->getConnection());

        $lock = $this->buildLock();

        if (!$lock->acquire()) {
            throw new DbException('Migration lock could not be acquired.');
        }

        try {
            $history->checkTable();

            $rollbackMigrations = $this->getRollbackMigrations($batches, $steps, $plugin);

            if ($rollbackMigrations !== [] && !$lock->refresh()) {
                throw new DbException('Migration lock was lost.');
            }

            foreach ($rollbackMigrations as $migrationName => $className) {
                $migration = $this->container->build($className, ['forge' => $this->getForge()]);

                if (method_exists($migration, 'down')) {
                    $this->container->call([$migration, 'down']);
                }

                $history->delete($migrationName);

                $this->lastMigrationCount++;

                if (!$lock->refresh()) {
                    throw new DbException('Migration lock was lost.');
                }
            }
        } finally {
            $lock->release();
        }

        return $this;
    }

    /**
     * Sets the Connection.
     *
     * @param Connection $connection The Connection.
     * @return static The MigrationRunner instance.
     */
    public function setConnection(Connection $connection): static
    {
        $this->connection = $connection;
        $this->histories = [];
        $this->migrations = [];

        return $this;
    }

    /**
     * Sets the migration lock lifetime.
     *
     * @param int $lockExpires The migration lock lifetime in seconds.
     * @return static The MigrationRunner instance.
     *
     * @throws InvalidArgumentException If the expiration is not valid.
     */
    public function setLockExpires(int $lockExpires): static
    {
        if ($lockExpires < 1) {
            throw new InvalidArgumentException('Migration lock expiration must be greater than 0.');
        }

        $this->lockExpires = $lockExpires;

        return $this;
    }

    /**
     * Builds the migration lock.
     *
     * @return Lock The Lock instance.
     */
    protected function buildLock(): Lock
    {
        return $this->getConnection()
            ->lock(MigrationsPreset::TABLE, $this->lockExpires);
    }

    /**
     * Clears cached lookups when the registered namespaces change.
     */
    protected function clearNamespaceCache(): void
    {
        $this->migrations = [];
    }

    /**
     * Finds the migration classes.
     *
     * Migrations are discovered by scanning the configured namespaces for files matching
     * `Migration_*.php` and filtering to non-abstract subclasses of {@see Migration}.
     * The migration name is derived from the class short name after the `Migration_` prefix.
     *
     * @param string[] $namespaces The migration namespaces.
     * @return array<string, class-string<Migration>> The migration classes.
     */
    protected function findMigrations(array $namespaces): array
    {
        $migrations = [];
        foreach ($namespaces as $namespace) {
            $folders = $this->loader->findFolders($namespace);

            foreach ($folders as $folder) {
                $directory = new DirectoryIterator($folder);
                $iterator = new RegexIterator($directory, '/\AMigration_\w+.*\.php\z/');

                foreach ($iterator as $item) {
                    if ($item->isDir()) {
                        continue;
                    }

                    $name = $item->getBasename('.php');

                    $className = $namespace.$name;

                    if (!is_subclass_of($className, Migration::class)) {
                        continue;
                    }

                    $reflection = new ReflectionClass($className);

                    if ($reflection->isAbstract()) {
                        continue;
                    }

                    $name = $reflection->getShortName() |> substr(?, 10);

                    $migrations[$name] = $className;
                }
            }
        }

        ksort($migrations, SORT_NATURAL);

        return $migrations;
    }

    /**
     * Resolves the history and discovery cache key for the application or a plugin.
     *
     * @param string|null $plugin The plugin name, or null for the application.
     * @return string The cache key.
     *
     * @throws InvalidArgumentException If the plugin has no registered migration namespace.
     */
    protected function getPluginKey(string|null $plugin): string
    {
        if ($plugin !== null && !isset($this->pluginNamespaces[$plugin])) {
            throw new InvalidArgumentException(sprintf(
                'No migration namespace is registered for plugin `%s`.',
                $plugin
            ));
        }

        return $plugin ?? '';
    }
}
