<?php
declare(strict_types=1);

namespace Fyre\Commands;

use DateTimeImmutable;
use Fyre\Console\Command;
use Fyre\Console\Console;
use Fyre\Scheduling\Schedule;
use Override;

/**
 * Lists scheduled tasks without running them.
 */
class ScheduleListCommand extends Command
{
    #[Override]
    protected readonly string|null $alias = 'schedule:list';

    #[Override]
    protected readonly string $description = 'List scheduled tasks and their next run times.';

    /**
     * {@inheritDoc}
     *
     * @param Console $io The Console.
     * @param Schedule $schedule The Schedule.
     * @param DateTimeImmutable $time The reference time for this invocation.
     */
    public function __construct(
        Console $io,
        protected Schedule $schedule,
        protected DateTimeImmutable $time
    ) {
        parent::__construct($io);
    }

    /**
     * Runs the command.
     *
     * @return int|null The exit code.
     */
    public function run(): int|null
    {
        $tasks = $this->schedule->getTasks();

        if ($tasks === []) {
            $this->io->info('No scheduled tasks.');

            return static::CODE_SUCCESS;
        }

        $data = [];

        foreach ($tasks as $name => $task) {
            $data[] = [
                $name,
                $task->getTimeZone(),
                $task->nextRun($this->time)->format('Y-m-d H:i P'),
            ];
        }

        $this->io->table($data, ['Task', 'Time zone', 'Next run']);

        return static::CODE_SUCCESS;
    }
}
