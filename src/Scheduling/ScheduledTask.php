<?php
declare(strict_types=1);

namespace Fyre\Scheduling;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Fyre\Cache\CacheManager;
use Fyre\Cache\Exceptions\CacheException;
use Fyre\Core\Traits\DebugTrait;
use InvalidArgumentException;

use function date_default_timezone_get;
use function hash;
use function sprintf;

/**
 * Defines when a scheduled task runs and how it coordinates with other workers.
 */
class ScheduledTask
{
    use DebugTrait;

    protected Frequency $frequency;

    protected DateTimeZone $timeZone;

    /**
     * Constructs a ScheduledTask.
     *
     * @param string $name The task name.
     * @param Closure(): void $callback The task callback.
     * @param Frequency|null $frequency The frequency, defaulting to every minute.
     * @param string|null $timeZone The time zone name.
     * @param int|null $lockExpires The lock lifetime in seconds, or null to allow overlapping runs.
     * @param string $cache The cache configuration key.
     *
     * @throws InvalidArgumentException If the lock lifetime is invalid.
     */
    public function __construct(
        protected string $name,
        protected Closure $callback,
        Frequency|null $frequency = null,
        string|null $timeZone = null,
        protected int|null $lockExpires = null,
        protected string $cache = CacheManager::DEFAULT
    ) {
        if ($this->lockExpires !== null && $this->lockExpires < 1) {
            throw new InvalidArgumentException('The lock lifetime must be greater than zero.');
        }

        $this->frequency = $frequency ?? Frequency::everyMinutes(1);
        $this->timeZone = new DateTimeZone($timeZone ?? date_default_timezone_get());
    }

    /**
     * Returns the task time zone.
     *
     * @return string The time zone name.
     */
    public function getTimeZone(): string
    {
        return $this->timeZone->getName();
    }

    /**
     * Checks whether the task is due in the given minute.
     *
     * @param DateTimeImmutable $time The time to check.
     * @return bool Whether the task is due.
     */
    public function isDue(DateTimeImmutable $time): bool
    {
        return $time->setTimezone($this->timeZone) |> $this->frequency->isDue(...);
    }

    /**
     * Returns the first scheduled minute after a given instant.
     *
     * @param DateTimeImmutable $after The reference time.
     * @return DateTimeImmutable The next run in the task time zone.
     */
    public function nextRun(DateTimeImmutable $after): DateTimeImmutable
    {
        return $after->setTimezone($this->timeZone) |> $this->frequency->nextRun(...);
    }

    /**
     * Runs the task unless another worker holds its lock.
     *
     * @param CacheManager $cacheManager The CacheManager.
     * @return bool Whether the task ran.
     *
     * @throws CacheException If the configured cache cannot coordinate workers.
     */
    public function run(CacheManager $cacheManager): bool
    {
        if ($this->lockExpires === null) {
            ($this->callback)();

            return true;
        }

        if (!$cacheManager->hasConfig($this->cache)) {
            throw new CacheException(sprintf(
                'Cache config `%s` does not exist.',
                $this->cache
            ));
        }

        $cache = $cacheManager->use($this->cache);

        if (!$cache->supportsSharedLocks()) {
            throw new CacheException(sprintf(
                'Cache `%s` does not support shared locks.',
                $this->cache
            ));
        }

        $key = 'schedule.'.hash('sha256', $this->name);
        $lock = $cache->lock($key, $this->lockExpires);

        if (!$lock->acquire()) {
            return false;
        }

        try {
            ($this->callback)();
        } finally {
            $lock->release();
        }

        return true;
    }
}
