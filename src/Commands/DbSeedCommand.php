<?php
declare(strict_types=1);

namespace Fyre\Commands;

use Fyre\Console\Command;
use Fyre\Console\Console;
use Fyre\DB\Exceptions\DbException;
use Fyre\DB\Seed\SeederRunner;
use Override;

use function sprintf;

/**
 * Implements the db seed console command.
 *
 * Runs a named seeder using the configured seeder namespaces.
 */
class DbSeedCommand extends Command
{
    #[Override]
    protected readonly string|null $alias = 'db:seed';

    #[Override]
    protected readonly string $description = 'Run a database seeder.';

    #[Override]
    protected readonly array $options = [
        'name' => [
            'help' => 'Name of the seeder to run.',
            'text' => 'Please enter a name for the seeder',
            'required' => true,
        ],
    ];

    /**
     * {@inheritDoc}
     *
     * @param Console $io The Console.
     * @param SeederRunner $seederRunner The SeederRunner.
     */
    public function __construct(
        Console $io,
        protected SeederRunner $seederRunner
    ) {
        parent::__construct($io);
    }

    /**
     * Runs the command.
     *
     * @param string $name The seeder name.
     * @return int|null The exit code.
     */
    public function run(string $name): int|null
    {
        try {
            $this->seederRunner->run($name);
        } catch (DbException $e) {
            $e->getMessage() |> $this->io->error(...);

            return static::CODE_ERROR;
        }

        sprintf(
            'Seeded: %s',
            $name
        ) |> $this->io->success(...);

        return static::CODE_SUCCESS;
    }
}
