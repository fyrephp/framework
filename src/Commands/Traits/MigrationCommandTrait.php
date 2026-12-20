<?php
declare(strict_types=1);

namespace Fyre\Commands\Traits;

use Closure;
use Fyre\Console\Command;

use function array_reverse;
use function in_array;
use function sprintf;

/**
 * Selects the migration histories for a command.
 *
 * @internal
 *
 * @phpstan-require-extends Command
 */
trait MigrationCommandTrait
{
    /**
     * Runs a command for the selected migration histories.
     *
     * @param string $db The connection key.
     * @param string|null $plugin The plugin name.
     * @param bool $all Whether to include the application and all registered plugins.
     * @param Closure(string|null): void $callback The operation to perform.
     * @param bool $reverse Whether to process plugins in reverse order before the application.
     * @return int The exit code.
     */
    protected function runMigrations(
        string $db,
        string|null $plugin,
        bool $all,
        Closure $callback,
        bool $reverse = false
    ): int {
        if ($plugin !== null && $all) {
            $this->io->error('The --plugin and --all options cannot be used together.');

            return static::CODE_ERROR;
        }

        $plugins = $this->migrationRunner->getPluginNames();

        if ($plugin !== null && !in_array($plugin, $plugins, true)) {
            sprintf(
                'No migration namespace is registered for plugin `%s`.',
                $plugin
            ) |> $this->io->error(...);

            return static::CODE_ERROR;
        }

        $connection = $this->connectionManager->use($db);
        $this->migrationRunner->setConnection($connection);

        if (!$all) {
            $callback($plugin);

            return static::CODE_SUCCESS;
        }

        $names = [null, ...$plugins];

        if ($reverse) {
            $names = array_reverse($names);
        }

        foreach ($names as $name) {
            $this->io->info($name === null ? 'Application' : 'Plugin '.$name);

            $callback($name);
        }

        return static::CODE_SUCCESS;
    }
}
