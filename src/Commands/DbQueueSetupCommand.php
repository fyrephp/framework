<?php
declare(strict_types=1);

namespace Fyre\Commands;

use Fyre\Console\Command;
use Fyre\Console\Console;
use Fyre\DB\ConnectionManager;
use Fyre\DB\Forge\Presets\QueueJobsPreset;
use Fyre\DB\Forge\Presets\QueueStatsPreset;
use Override;

/**
 * Implements the db queue setup console command.
 *
 * Initializes database queue storage.
 */
class DbQueueSetupCommand extends Command
{
    #[Override]
    protected readonly string|null $alias = 'db:queue:setup';

    #[Override]
    protected readonly string $description = 'Initialize database queue storage.';

    #[Override]
    protected readonly array $options = [
        'db' => [
            'help' => 'Database connection to use.',
            'default' => ConnectionManager::DEFAULT,
        ],
    ];

    /**
     * {@inheritDoc}
     *
     * @param Console $io The Console.
     * @param ConnectionManager $connectionManager The ConnectionManager.
     * @param QueueJobsPreset $jobsPreset The QueueJobsPreset.
     * @param QueueStatsPreset $statsPreset The QueueStatsPreset.
     */
    public function __construct(
        Console $io,
        protected ConnectionManager $connectionManager,
        protected QueueJobsPreset $jobsPreset,
        protected QueueStatsPreset $statsPreset,
    ) {
        parent::__construct($io);
    }

    /**
     * Runs the command.
     *
     * @param string $db The connection key.
     * @return int|null The exit code.
     */
    public function run(string $db): int|null
    {
        $connection = $this->connectionManager->use($db);
        $exists = $this->jobsPreset->exists($connection) && $this->statsPreset->exists($connection);

        $this->jobsPreset->check($connection);
        $this->statsPreset->check($connection);

        if ($exists) {
            $this->io->info('Database queue storage is already initialized.');
        } else {
            $this->io->success('Database queue storage initialized.');
        }

        return static::CODE_SUCCESS;
    }
}
