<?php
declare(strict_types=1);

namespace Fyre\Scheduling;

use DateTimeImmutable;
use Fyre\Core\Traits\DebugTrait;
use InvalidArgumentException;

/**
 * Defines a recurring schedule in local time.
 *
 * @phpstan-consistent-constructor
 */
class Frequency
{
    use DebugTrait;

    /**
     * Schedules a task daily at a local time.
     *
     * @param int $hour The local hour from 0 to 23.
     * @param int $minute The minute of the hour.
     * @return static The new Frequency.
     *
     * @throws InvalidArgumentException If the time is invalid.
     */
    public static function dailyAt(int $hour, int $minute = 0): static
    {
        return new static(hour: $hour, minute: $minute);
    }

    /**
     * Schedules a task at regular minute intervals starting on the hour.
     *
     * @param int $minutes The number of minutes between runs.
     * @return static The new Frequency.
     *
     * @throws InvalidArgumentException If the interval does not divide an hour evenly.
     */
    public static function everyMinutes(int $minutes): static
    {
        if ($minutes < 1 || 60 % $minutes !== 0) {
            throw new InvalidArgumentException('The interval must divide 60 minutes evenly.');
        }

        return new static(interval: $minutes);
    }

    /**
     * Schedules a task hourly at a given minute.
     *
     * @param int $minute The minute of the hour.
     * @return static The new Frequency.
     *
     * @throws InvalidArgumentException If the minute is invalid.
     */
    public static function hourlyAt(int $minute = 0): static
    {
        return new static(minute: $minute);
    }

    /**
     * Schedules a task weekly on an ISO weekday at a local time.
     *
     * @param int $day The weekday from Monday (1) to Sunday (7).
     * @param int $hour The local hour from 0 to 23.
     * @param int $minute The minute of the hour.
     * @return static The new Frequency.
     *
     * @throws InvalidArgumentException If the day or time is invalid.
     */
    public static function weeklyOn(int $day, int $hour = 0, int $minute = 0): static
    {
        if ($day < 1 || $day > 7) {
            throw new InvalidArgumentException('The weekday must be between 1 and 7.');
        }

        return new static(day: $day, hour: $hour, minute: $minute);
    }

    /**
     * Constructs a Frequency.
     *
     * @param int $interval The interval in minutes.
     * @param int|null $day The ISO weekday, or null for every day.
     * @param int|null $hour The local hour, or null for every hour.
     * @param int $minute The starting minute.
     *
     * @throws InvalidArgumentException If the hour or minute is invalid.
     */
    protected function __construct(
        protected int $interval = 60,
        protected int|null $day = null,
        protected int|null $hour = null,
        protected int $minute = 0
    ) {
        if ($hour !== null && ($hour < 0 || $hour > 23)) {
            throw new InvalidArgumentException('The hour must be between 0 and 23.');
        }

        if ($minute < 0 || $minute > 59) {
            throw new InvalidArgumentException('The minute must be between 0 and 59.');
        }
    }

    /**
     * Checks whether the task is due in the given minute.
     *
     * @param DateTimeImmutable $time The local time to check.
     * @return bool Whether the task is due.
     */
    public function isDue(DateTimeImmutable $time): bool
    {
        return $this->minutesUntilNextCheck($time) === 0;
    }

    /**
     * Returns the first scheduled minute after a given instant.
     *
     * @param DateTimeImmutable $after The reference time.
     * @return DateTimeImmutable The next run in the same time zone.
     */
    public function nextRun(DateTimeImmutable $after): DateTimeImmutable
    {
        $timestamp = $after->getTimestamp() - (int) $after->format('s');
        $date = $after->setTimestamp($timestamp + 60);

        while (($minutes = $this->minutesUntilNextCheck($date)) > 0) {
            $timestamp = $date->getTimestamp();
            $next = $date->setTimestamp($timestamp + $minutes * 60);

            // A clock change can introduce a matching local minute inside the skipped interval.
            $date = $next->getOffset() === $date->getOffset() ?
                $next :
                $date->setTimestamp($timestamp + 60);
        }

        return $date;
    }

    /**
     * Returns the number of local minutes to skip before checking the schedule again.
     *
     * @param DateTimeImmutable $date The date in the task time zone.
     * @return int The minutes to skip, or zero if the task is due.
     */
    protected function minutesUntilNextCheck(DateTimeImmutable $date): int
    {
        $minute = (int) $date->format('i');

        if (
            ($this->day !== null && (int) $date->format('N') !== $this->day) ||
            ($this->hour !== null && (int) $date->format('G') !== $this->hour)
        ) {
            return 60 - $minute;
        }

        // Adding a full hour keeps the remainder non-negative when the target minute has passed.
        return (60 + $this->minute - $minute) % $this->interval;
    }
}
