<?php
declare(strict_types=1);

namespace Tests\TestCase\Scheduling;

use DateTimeImmutable;
use Fyre\Scheduling\Frequency;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FrequencyTest extends TestCase
{
    public function testDailyAt(): void
    {
        $frequency = Frequency::dailyAt(23, 59);
        $time = new DateTimeImmutable('2026-05-15 23:58:30 UTC');

        $this->assertFalse(
            $frequency->isDue($time)
        );

        $this->assertTrue(
            $frequency->isDue($time->modify('+1 minute'))
        );

        $this->assertSame(
            '23:59:00',
            $frequency->nextRun($time)->format('H:i:s')
        );
    }

    public function testEveryMinutes(): void
    {
        $frequency = Frequency::everyMinutes(15);

        $time = new DateTimeImmutable('2026-05-15 12:29:35 UTC');

        $this->assertFalse(
            $frequency->isDue($time)
        );

        $this->assertTrue(
            $frequency->isDue($time->modify('+1 minute'))
        );

        $this->assertSame(
            '12:30:00',
            $frequency->nextRun($time)->format('H:i:s')
        );
    }

    public function testHourlyAt(): void
    {
        $frequency = Frequency::hourlyAt(45);

        $time = new DateTimeImmutable('2026-05-15 12:45 UTC');

        $this->assertTrue(
            $frequency->isDue($time)
        );

        $this->assertSame(
            '13:45',
            $frequency->nextRun($time)->format('H:i')
        );
    }

    public function testInvalidDay(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The weekday must be between 1 and 7.');

        Frequency::weeklyOn(0);
    }

    public function testInvalidHour(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The hour must be between 0 and 23.');

        Frequency::dailyAt(24);
    }

    public function testInvalidInterval(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The interval must divide 60 minutes evenly.');

        Frequency::everyMinutes(7);
    }

    public function testInvalidMinute(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The minute must be between 0 and 59.');

        Frequency::hourlyAt(60);
    }

    public function testWeeklyOn(): void
    {
        $frequency = Frequency::weeklyOn(5, 17);

        $time = new DateTimeImmutable('2026-05-15 17:00 UTC');

        $this->assertTrue(
            $frequency->isDue($time)
        );

        $this->assertFalse(
            $frequency->isDue($time->modify('+1 day'))
        );

        $this->assertSame(
            '2026-05-22 17:00',
            $frequency->nextRun($time)->format('Y-m-d H:i')
        );
    }

    public function testWeeklyOnAtMidnight(): void
    {
        $frequency = Frequency::weeklyOn(1);
        $time = new DateTimeImmutable('2026-05-17 23:59 UTC');

        $this->assertSame(
            '2026-05-18 00:00',
            $frequency->nextRun($time)->format('Y-m-d H:i')
        );
    }

    public function testWeeklyOnWithMinute(): void
    {
        $frequency = Frequency::weeklyOn(1, 9, 30);

        $this->assertTrue(
            $frequency->isDue(new DateTimeImmutable('2026-05-18 09:30 UTC'))
        );
    }
}
