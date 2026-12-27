<?php
declare(strict_types=1);

namespace Tests\TestCase\Scheduling;

use DateTimeImmutable;
use Fyre\Cache\CacheManager;
use Fyre\Cache\Handlers\File\FileCacher;
use Fyre\Core\Container;
use Fyre\Scheduling\Frequency;
use Fyre\Scheduling\ScheduledTask;
use Override;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function rmdir;

final class ScheduledTaskTest extends TestCase
{
    public function testDailyAt(): void
    {
        $task = new ScheduledTask(
            'reports',
            static function(): void {},
            Frequency::dailyAt(2, 15),
            'Australia/Brisbane'
        );

        $time = new DateTimeImmutable('2026-05-15 16:15:59 UTC');

        $this->assertTrue(
            $task->isDue($time)
        );

        $this->assertFalse(
            $task->isDue($time->modify('+1 second'))
        );

        $this->assertSame(
            '2026-05-17 02:15:00 +10:00',
            $task->nextRun($time)->format('Y-m-d H:i:s P')
        );
    }

    public function testDefaultFrequency(): void
    {
        $task = new ScheduledTask('reports', static function(): void {}, timeZone: 'UTC');
        $time = new DateTimeImmutable('2026-05-15 16:59:17 UTC');

        $this->assertTrue(
            $task->isDue($time)
        );

        $this->assertSame(
            '17:00:00',
            $task->nextRun($time)->format('H:i:s')
        );
    }

    public function testHalfHourClockChange(): void
    {
        $task = new ScheduledTask(
            'reports',
            static function(): void {},
            Frequency::hourlyAt(45),
            'Australia/Lord_Howe'
        );

        $time = new DateTimeImmutable('2026-04-04 14:45 UTC');

        $this->assertSame(
            '2026-04-05 01:45 +10:30',
            $task->nextRun($time)->format('Y-m-d H:i P')
        );
    }

    public function testLockReleasedAfterFailure(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Task failed.');

        $manager = new Container()->use(CacheManager::class);
        $manager->setConfig('locks', [
            'className' => FileCacher::class,
            'path' => 'tmp/schedule',
        ]);

        $other = new ScheduledTask('reports', static function(): void {}, lockExpires: 300, cache: 'locks');

        $task = new ScheduledTask('reports', static function(): void {
            throw new RuntimeException('Task failed.');
        }, lockExpires: 300, cache: 'locks');

        try {
            $task->run($manager);
        } finally {

            $this->assertTrue(
                $other->run($manager)
            );
        }
    }

    public function testRepeatedLocalTime(): void
    {
        $task = new ScheduledTask(
            'reports',
            static function(): void {},
            Frequency::dailyAt(1, 30),
            'America/New_York'
        );

        $first = new DateTimeImmutable('2026-11-01 05:30 UTC');
        $second = new DateTimeImmutable('2026-11-01 06:30 UTC');

        $this->assertTrue(
            $task->isDue($first)
        );

        $this->assertTrue(
            $task->isDue($second)
        );

        $this->assertSame(
            '2026-11-01 01:30 -05:00',
            $task->nextRun($first)->format('Y-m-d H:i P')
        );
    }

    public function testSkippedLocalTime(): void
    {
        $task = new ScheduledTask(
            'reports',
            static function(): void {},
            Frequency::dailyAt(2, 30),
            'America/New_York'
        );

        $time = new DateTimeImmutable('2026-03-08 06:59 UTC');

        $this->assertFalse(
            $task->isDue($time->modify('+31 minutes'))
        );

        $this->assertSame(
            '2026-03-09 02:30 -04:00',
            $task->nextRun($time)->format('Y-m-d H:i P')
        );
    }

    public function testWithoutOverlapping(): void
    {
        $options = [
            'className' => FileCacher::class,
            'path' => 'tmp/schedule',
        ];

        $first = new Container()->use(CacheManager::class);
        $first->setConfig('locks', $options);

        $second = new Container()->use(CacheManager::class);
        $second->setConfig('locks', $options);

        $other = new ScheduledTask('reports', static function(): void {}, lockExpires: 300, cache: 'locks');

        $task = new ScheduledTask('reports', function() use ($other, $second): void {
            $this->assertFalse(
                $other->run($second)
            );
        }, lockExpires: 300, cache: 'locks');

        $this->assertTrue(
            $task->run($first)
        );

        // A completed task does not reserve the rest of the minute.
        $this->assertTrue(
            $other->run($second)
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        @rmdir('tmp/schedule');
    }
}
