<?php
declare(strict_types=1);

namespace Fyre\Scheduling;

use Closure;
use DateTimeImmutable;
use Fyre\Cache\CacheManager;
use Fyre\Console\Command;
use Fyre\Console\CommandRunner;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Queue\Queue;
use Fyre\Queue\QueueManager;
use InvalidArgumentException;
use RuntimeException;

use function array_filter;
use function sprintf;
use function trim;

/**
 * Registers recurring commands and queued jobs by name.
 */
class Schedule
{
    use DebugTrait;

    /**
     * @var array<string, ScheduledTask>
     */
    protected array $tasks = [];

    /**
     * Constructs a Schedule.
     *
     * @param CommandRunner $commandRunner The CommandRunner.
     * @param QueueManager $queueManager The QueueManager.
     */
    public function __construct(
        protected CommandRunner $commandRunner,
        protected QueueManager $queueManager
    ) {}

    /**
     * Schedules a console command.
     *
     * @param string $name The command name.
     * @param Frequency|null $frequency The frequency, defaulting to every minute.
     * @param string|null $timeZone The time zone name.
     * @param array<array-key, mixed> $arguments The command arguments.
     * @param string|null $as The task name, defaulting to the command name.
     * @param int|null $lockExpires The lock lifetime in seconds, or null to allow overlapping runs.
     * @param string $cache The cache configuration key.
     * @return ScheduledTask The scheduled task.
     *
     * @throws InvalidArgumentException If the command would run the scheduler recursively or the task is invalid.
     */
    public function command(
        string $name,
        Frequency|null $frequency = null,
        string|null $timeZone = null,
        array $arguments = [],
        string|null $as = null,
        int|null $lockExpires = null,
        string $cache = CacheManager::DEFAULT
    ): ScheduledTask {
        if ($name === 'schedule:run') {
            throw new InvalidArgumentException('Cannot schedule the scheduler itself.');
        }

        $callback = function() use ($name, $arguments): void {
            $code = $this->commandRunner->run($name, $arguments);

            if ($code !== Command::CODE_SUCCESS) {
                throw new RuntimeException(sprintf(
                    'Command `%s` exited with code %d.',
                    $name,
                    $code
                ));
            }
        };

        return $this->register($as ?? $name, $callback, $frequency, $timeZone, $lockExpires, $cache);
    }

    /**
     * Returns the tasks due in the specified minute.
     *
     * @param DateTimeImmutable $time The time to check.
     * @return array<string, ScheduledTask> The due tasks indexed by name.
     */
    public function getDueTasks(DateTimeImmutable $time): array
    {
        return array_filter(
            $this->tasks,
            static fn(ScheduledTask $task): bool => $task->isDue($time)
        );
    }

    /**
     * Returns the registered tasks.
     *
     * @return array<string, ScheduledTask> The tasks indexed by name.
     */
    public function getTasks(): array
    {
        return $this->tasks;
    }

    /**
     * Schedules a job for dispatch to a queue.
     *
     * @param class-string $className The job class.
     * @param Frequency|null $frequency The frequency, defaulting to every minute.
     * @param string|null $timeZone The time zone name.
     * @param array<string, mixed> $arguments The job arguments.
     * @param array<string, mixed> $options The job options.
     * @param string|null $as The task name, defaulting to the job class.
     * @param int|null $lockExpires The lock lifetime in seconds, or null to allow overlapping dispatches.
     * @param string $cache The cache configuration key.
     * @return ScheduledTask The scheduled task.
     *
     * @throws InvalidArgumentException If the task is invalid.
     */
    public function job(
        string $className,
        Frequency|null $frequency = null,
        string|null $timeZone = null,
        array $arguments = [],
        array $options = [],
        string|null $as = null,
        int|null $lockExpires = null,
        string $cache = CacheManager::DEFAULT
    ): ScheduledTask {
        $callback = function() use ($className, $arguments, $options): void {
            if (!$this->queueManager->enqueue($className, $arguments, $options)) {
                throw new RuntimeException(sprintf(
                    'Queue `%s` rejected the job.',
                    $options['queue'] ?? Queue::DEFAULT
                ));
            }
        };

        return $this->register($as ?? $className, $callback, $frequency, $timeZone, $lockExpires, $cache);
    }

    /**
     * Registers a task.
     *
     * @param string $name The task name.
     * @param Closure(): void $callback The task callback.
     * @param Frequency|null $frequency The task frequency.
     * @param string|null $timeZone The time zone name.
     * @param int|null $lockExpires The lock lifetime in seconds.
     * @param string $cache The cache configuration key.
     * @return ScheduledTask The scheduled task.
     *
     * @throws InvalidArgumentException If the task is invalid or the name is already registered.
     */
    protected function register(
        string $name,
        Closure $callback,
        Frequency|null $frequency,
        string|null $timeZone,
        int|null $lockExpires,
        string $cache
    ): ScheduledTask {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A scheduled task must have a name.');
        }

        if (isset($this->tasks[$name])) {
            throw new InvalidArgumentException(sprintf(
                'Scheduled task `%s` already exists.',
                $name
            ));
        }

        return $this->tasks[$name] = new ScheduledTask(
            $name,
            $callback,
            $frequency,
            $timeZone,
            $lockExpires,
            $cache
        );
    }
}
