<?php
declare(strict_types=1);

namespace Tests\TestCase\Scheduling;

use DateTimeImmutable;
use Fyre\Core\Container;
use Fyre\Scheduling\Frequency;
use Fyre\Scheduling\Schedule;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Mock\Jobs\MockJob;

final class ScheduleTest extends TestCase
{
    protected Schedule $schedule;

    public function testDuplicateName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Scheduled task `reports` already exists.');

        $this->schedule->command('tester', as: 'reports');

        $this->schedule->job(MockJob::class, as: 'reports');
    }

    public function testEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('A scheduled task must have a name.');

        $this->schedule->command('tester', as: ' ');
    }

    public function testFrequencyInDifferentTimeZones(): void
    {
        $frequency = Frequency::dailyAt(12);

        $london = $this->schedule->command('tester', $frequency, 'Europe/London', as: 'london');
        $brisbane = $this->schedule->command('tester', $frequency, 'Australia/Brisbane', as: 'brisbane');

        $time = new DateTimeImmutable('2026-05-15 11:00 UTC');

        $this->assertTrue(
            $london->isDue($time)
        );

        $this->assertFalse(
            $brisbane->isDue($time)
        );
    }

    public function testGetDueTasks(): void
    {
        $command = $this->schedule->command('tester', Frequency::everyMinutes(15), 'UTC');
        $this->schedule->command('tester', Frequency::hourlyAt(30), 'UTC', as: 'later');

        $job = $this->schedule->job(
            MockJob::class,
            Frequency::dailyAt(22),
            'Australia/Brisbane',
            as: 'reports'
        );

        $time = new DateTimeImmutable('2026-05-15 12:00:30 UTC');

        $this->assertSame(
            ['tester' => $command, 'reports' => $job],
            $this->schedule->getDueTasks($time)
        );
    }

    public function testGetTasks(): void
    {
        $command = $this->schedule->command('tester');
        $job = $this->schedule->job(MockJob::class);

        $this->assertSame(
            ['tester' => $command, MockJob::class => $job],
            $this->schedule->getTasks()
        );
    }

    public function testInvalidLockLifetime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The lock lifetime must be greater than zero.');

        try {
            $this->schedule->command('tester', lockExpires: 0);
        } finally {
            $this->assertSame(
                [],
                $this->schedule->getTasks()
            );
        }
    }

    public function testRecursiveCommand(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Cannot schedule the scheduler itself.');

        $this->schedule->command('schedule:run');
    }

    #[Override]
    protected function setUp(): void
    {
        $this->schedule = new Container()->use(Schedule::class);
    }
}
