<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\DateTime\DateTime;

use DateTimeImmutable;
use Fyre\Utility\DateTime\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;

trait TransitionTestTrait
{
    /**
     * @return array<string, array{int[], string, string}>
     */
    public static function transitionArrayProvider(): array
    {
        return [
            'dst post transition' => [
                [2019, 4, 7, 3, 1, 0, 0],
                '+11:00',
                'Sun Apr 07 2019 02:01:00 +1000 (Australia/Sydney)',
            ],
            'dst pre transition' => [
                [2019, 4, 7, 2, 1, 0, 0],
                '+11:00',
                'Sun Apr 07 2019 02:01:00 +1100 (Australia/Sydney)',
            ],
            'non dst post transition' => [
                [2019, 4, 7, 3, 1, 0, 0],
                '+10:00',
                'Sun Apr 07 2019 03:01:00 +1000 (Australia/Sydney)',
            ],
            'non dst pre transition' => [
                [2019, 4, 7, 2, 1, 0, 0],
                '+10:00',
                'Sun Apr 07 2019 02:01:00 +1000 (Australia/Sydney)',
            ],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function transitionFormatProvider(): array
    {
        return [
            'dst post transition' => ['07/04/2019 03:01:00 +11:00', 'Sun Apr 07 2019 02:01:00 +1000 (Australia/Sydney)'],
            'dst pre transition' => ['07/04/2019 02:01:00 +11:00', 'Sun Apr 07 2019 02:01:00 +1100 (Australia/Sydney)'],
            'non dst post transition' => ['07/04/2019 03:01:00 +10:00', 'Sun Apr 07 2019 03:01:00 +1000 (Australia/Sydney)'],
            'non dst pre transition' => ['07/04/2019 02:01:00 +10:00', 'Sun Apr 07 2019 02:01:00 +1000 (Australia/Sydney)'],
        ];
    }

    public function testDstTransitionAddDay(): void
    {
        $date1 = DateTime::createFromArray([2023, 9, 30, 23, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->addDay();

        $this->assertSame(
            'Sat Sep 30 2023 23:00:00 +1000 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Oct 01 2023 23:00:00 +1100 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionAddHour(): void
    {
        $date1 = DateTime::createFromArray([2023, 10, 1, 1, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->addHour();

        $this->assertSame(
            'Sun Oct 01 2023 01:00:00 +1000 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Oct 01 2023 03:00:00 +1100 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionAddHourReverse(): void
    {
        $date1 = DateTime::createFromArray([2023, 4, 2, 1, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->addHour();
        $date3 = $date2->addHour();

        $this->assertSame(
            'Sun Apr 02 2023 01:00:00 +1100 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Apr 02 2023 02:00:00 +1100 (Australia/Sydney)',
            $date2->toString()
        );

        $this->assertSame(
            'Sun Apr 02 2023 02:00:00 +1000 (Australia/Sydney)',
            $date3->toString()
        );
    }

    public function testDstTransitionAddMonth(): void
    {
        $date1 = DateTime::createFromArray([2023, 9, 30, 23, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->addMonth();

        $this->assertSame(
            'Sat Sep 30 2023 23:00:00 +1000 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Mon Oct 30 2023 23:00:00 +1100 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionAddYear(): void
    {
        $date1 = DateTime::createFromArray([2023, 10, 1, 3, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->addYear();

        $this->assertSame(
            'Sun Oct 01 2023 03:00:00 +1100 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Tue Oct 01 2024 03:00:00 +1000 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionBackward(): void
    {
        $date = DateTime::createFromArray([2023, 4, 2, 2, 0, 0, 0], 'Australia/Sydney');

        $this->assertSame(
            'Sun Apr 02 2023 02:00:00 +1000 (Australia/Sydney)',
            $date->toString()
        );
    }

    public function testDstTransitionDiff(): void
    {
        $first = new DateTime('2024-11-03 01:45:01.125-04:00', 'America/New_York');
        $second = new DateTime('2024-11-03 01:45:01.125-05:00', 'America/New_York');

        $this->assertSame(0, $first->diffInHours($first));
        $this->assertSame(-1, $first->diffInHours($second));
        $this->assertSame(1, $second->diffInHours($first));

        $this->assertSame(60, $second->diffInMinutes($first));
        $this->assertSame(3600, $second->diffInSeconds($first));
    }

    public function testDstTransitionForward(): void
    {
        $date = DateTime::createFromArray([2023, 10, 1, 2, 0, 0, 0], 'Australia/Sydney');

        $this->assertSame(
            'Sun Oct 01 2023 03:00:00 +1100 (Australia/Sydney)',
            $date->toString()
        );
    }

    public function testDstTransitionFromDate(): void
    {
        $date1 = DateTime::createFromArray([2023, 10, 2, 0, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->withMonth(9, 30);

        $this->assertSame(
            'Mon Oct 02 2023 00:00:00 +1100 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sat Sep 30 2023 00:00:00 +1000 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionFromHour(): void
    {
        $date1 = DateTime::createFromArray([2023, 10, 1, 3, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->withHours(1);

        $this->assertSame(
            'Sun Oct 01 2023 03:00:00 +1100 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Oct 01 2023 01:00:00 +1000 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionFromMonth(): void
    {
        $date1 = DateTime::createFromArray([2023, 10, 2, 0, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->withMonth(9);

        $this->assertSame(
            'Mon Oct 02 2023 00:00:00 +1100 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sat Sep 02 2023 00:00:00 +1000 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionFromNativeDateTime(): void
    {
        $first = new DateTimeImmutable('2024-11-03 01:45:01.125-04:00');
        $second = new DateTimeImmutable('2024-11-03 01:45:01.125-05:00');

        $this->assertSame(
            '2024-11-03T05:45:01.125+00:00',
            DateTime::createFromNativeDateTime($first, 'America/New_York')->toIsoString()
        );

        $this->assertSame(
            '2024-11-03T06:45:01.125+00:00',
            DateTime::createFromNativeDateTime($second, 'America/New_York')->toIsoString()
        );
    }

    public function testDstTransitionFromYear(): void
    {
        $date1 = DateTime::createFromArray([2024, 10, 1, 3, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->withYear(2023);

        $this->assertSame(
            'Tue Oct 01 2024 03:00:00 +1000 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Oct 01 2023 03:00:00 +1100 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionSubtractDay(): void
    {
        $date1 = DateTime::createFromArray([2023, 10, 2, 0, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->subDay();

        $this->assertSame(
            'Mon Oct 02 2023 00:00:00 +1100 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Oct 01 2023 00:00:00 +1000 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionSubtractHour(): void
    {
        $date1 = DateTime::createFromArray([2023, 10, 1, 3, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->subHour();

        $this->assertSame(
            'Sun Oct 01 2023 03:00:00 +1100 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Oct 01 2023 01:00:00 +1000 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionSubtractHourReverse(): void
    {
        $date1 = DateTime::createFromArray([2023, 4, 2, 3, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->subHour();
        $date3 = $date2->subHour();

        $this->assertSame(
            'Sun Apr 02 2023 03:00:00 +1000 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Apr 02 2023 02:00:00 +1000 (Australia/Sydney)',
            $date2->toString()
        );

        $this->assertSame(
            'Sun Apr 02 2023 02:00:00 +1100 (Australia/Sydney)',
            $date3->toString()
        );
    }

    public function testDstTransitionSubtractMonth(): void
    {
        $date1 = DateTime::createFromArray([2023, 10, 2, 0, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->subMonth();

        $this->assertSame(
            'Mon Oct 02 2023 00:00:00 +1100 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sat Sep 02 2023 00:00:00 +1000 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionSubtractYear(): void
    {
        $date1 = DateTime::createFromArray([2024, 10, 1, 3, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->subYear();

        $this->assertSame(
            'Tue Oct 01 2024 03:00:00 +1000 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Oct 01 2023 03:00:00 +1100 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionToDate(): void
    {
        $date1 = DateTime::createFromArray([2023, 9, 30, 23, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->withMonth(10, 1);

        $this->assertSame(
            'Sat Sep 30 2023 23:00:00 +1000 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Oct 01 2023 23:00:00 +1100 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionToHour(): void
    {
        $date1 = DateTime::createFromArray([2023, 10, 1, 1, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->withHours(3);

        $this->assertSame(
            'Sun Oct 01 2023 01:00:00 +1000 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Sun Oct 01 2023 03:00:00 +1100 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionToMonth(): void
    {
        $date1 = DateTime::createFromArray([2023, 9, 30, 23, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->withMonth(10);

        $this->assertSame(
            'Sat Sep 30 2023 23:00:00 +1000 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Mon Oct 30 2023 23:00:00 +1100 (Australia/Sydney)',
            $date2->toString()
        );
    }

    public function testDstTransitionToYear(): void
    {
        $date1 = DateTime::createFromArray([2023, 10, 1, 3, 0, 0, 0], 'Australia/Sydney');
        $date2 = $date1->withYear(2024);

        $this->assertSame(
            'Sun Oct 01 2023 03:00:00 +1100 (Australia/Sydney)',
            $date1->toString()
        );

        $this->assertSame(
            'Tue Oct 01 2024 03:00:00 +1000 (Australia/Sydney)',
            $date2->toString()
        );
    }

    /**
     * @param int[] $parts
     */
    #[DataProvider('transitionArrayProvider')]
    public function testTransitionFromArray(array $parts, string $timeZone, string $expected): void
    {
        $date1 = DateTime::createFromArray($parts, $timeZone);
        $date2 = $date1->withTimeZone('Australia/Sydney');

        $this->assertSame(
            $expected,
            $date2->toString()
        );
    }

    #[DataProvider('transitionFormatProvider')]
    public function testTransitionFromFormat(string $value, string $expected): void
    {
        $date1 = DateTime::createFromFormat('dd/MM/yyyy HH:mm:ss ZZZZZ', $value);
        $date2 = $date1->withTimeZone('Australia/Sydney');

        $this->assertSame(
            $expected,
            $date2->toString()
        );
    }
}
