<?php
declare(strict_types=1);

namespace Fyre\Commands;

use DateTimeImmutable;
use Fyre\Cache\CacheManager;
use Fyre\Console\Command;
use Fyre\Console\Console;
use Fyre\Scheduling\Schedule;
use Override;
use Throwable;

use function sprintf;

/**
 * Runs the tasks due in the current minute.
 */
class ScheduleRunCommand extends Command
{
    #[Override]
    protected readonly string|null $alias = 'schedule:run';

    #[Override]
    protected readonly string $description = 'Run due commands and dispatch scheduled jobs.';

    /**
     * {@inheritDoc}
     *
     * @param Console $io The Console.
     * @param Schedule $schedule The Schedule.
     * @param CacheManager $cacheManager The CacheManager.
     * @param DateTimeImmutable $time The reference time for this invocation.
     */
    public function __construct(
        Console $io,
        protected Schedule $schedule,
        protected CacheManager $cacheManager,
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
        $tasks = $this->schedule->getDueTasks($this->time);
        $code = static::CODE_SUCCESS;

        foreach ($tasks as $name => $task) {
            try {
                $ran = $this->io->withoutInput(fn(): bool => $task->run($this->cacheManager));

                if ($ran) {
                    sprintf('Ran `%s`.', $name) |> $this->io->success(...);
                } else {
                    sprintf(
                        'Skipped `%s` because the lock was unavailable.',
                        $name
                    ) |> $this->io->warning(...);
                }
            } catch (Throwable $e) {
                sprintf(
                    'Failed `%s`: %s',
                    $name,
                    $e->getMessage()
                ) |> $this->io->error(...);

                $code = static::CODE_ERROR;
            }
        }

        return $code;
    }
}
