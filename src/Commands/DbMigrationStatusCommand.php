<?php
declare(strict_types=1);

namespace Fyre\Commands;

use Fyre\Commands\Traits\MigrationCommandTrait;
use Fyre\Console\Command;
use Fyre\Console\Console;
use Fyre\DB\ConnectionManager;
use Fyre\DB\Migration\MigrationRunner;
use Override;

use function array_map;

/**
 * Implements the db status console command.
 *
 * Displays the status of discovered and recorded migrations.
 */
class DbMigrationStatusCommand extends Command
{
    use MigrationCommandTrait;

    #[Override]
    protected readonly string|null $alias = 'db:status';

    #[Override]
    protected readonly string $description = 'Display database migration status.';

    #[Override]
    protected readonly array $options = [
        'db' => [
            'help' => 'Database connection to use.',
            'default' => ConnectionManager::DEFAULT,
        ],
        'plugin' => [
            'help' => 'Select a registered plugin instead of the application.',
        ],
        'all' => [
            'help' => 'Include the application and all registered plugins.',
            'as' => 'boolean',
            'default' => false,
        ],
    ];

    /**
     * {@inheritDoc}
     *
     * @param Console $io The Console.
     * @param ConnectionManager $connectionManager The ConnectionManager.
     * @param MigrationRunner $migrationRunner The MigrationRunner.
     */
    public function __construct(
        Console $io,
        protected ConnectionManager $connectionManager,
        protected MigrationRunner $migrationRunner,
    ) {
        parent::__construct($io);
    }

    /**
     * Runs the command.
     *
     * @param string $db The connection key.
     * @param string|null $plugin The plugin name.
     * @param bool $all Whether to include the application and all registered plugins.
     * @return int|null The exit code.
     */
    public function run(
        string $db,
        string|null $plugin = null,
        bool $all = false
    ): int|null {
        return $this->runMigrations(
            $db,
            $plugin,
            $all,
            $this->displayStatus(...)
        );
    }

    /**
     * Displays the migration status.
     *
     * @param string|null $plugin The plugin name, or null for the application.
     */
    protected function displayStatus(string|null $plugin): void
    {
        $status = $this->migrationRunner->getStatus($plugin);

        if ($status === []) {
            $this->io->info('No migrations found.');

            return;
        }

        $data = array_map(
            static fn(array $data): array => [
                $data['migration'],
                $data['status'],
                $data['batch'] ?? '-',
            ],
            $status
        );

        $this->io->table($data, ['Migration', 'Status', 'Batch']);
    }
}
