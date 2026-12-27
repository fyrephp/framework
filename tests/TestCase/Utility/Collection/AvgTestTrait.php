<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Collection;

use Closure;
use Fyre\Utility\Collection;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;

trait AvgTestTrait
{
    /**
     * @return array<string, array{array<array<string, mixed>>, Closure|string}>
     */
    public static function avgPathProvider(): array
    {
        $items = [
            ['id' => 1, 'value' => 2],
            ['id' => 2, 'value' => 4],
            ['id' => 3, 'value' => 3],
            ['id' => 4, 'value' => 4],
            ['id' => 5, 'value' => 1],
            ['id' => 6, 'value' => 5],
            ['id' => 7, 'value' => 3],
        ];

        return [
            'field path' => [$items, 'value'],
            'callback' => [$items, static fn(array $item, int $key): int => $item['value']],
            'nested path' => [array_map(static fn(array $item): array => ['data' => $item], $items), 'data.value'],
        ];
    }

    public function testAvg(): void
    {
        $collection = new Collection([2, 4, 3, 4, 1, 5, 3]);

        $this->assertSame(
            3.142857142857143,
            $collection->avg()
        );
    }

    public function testAvgEmpty(): void
    {
        $this->assertNull(
            Collection::empty()->avg()
        );
    }

    public function testAvgIgnoresNull(): void
    {
        $collection = new Collection([0, null, 3]);

        $this->assertSame(1.5, $collection->avg());
    }

    /**
     * @param array<array<string, mixed>> $values
     */
    #[DataProvider('avgPathProvider')]
    public function testAvgPath(array $values, Closure|string $valuePath): void
    {
        $collection = new Collection($values);

        $this->assertSame(
            3.142857142857143,
            $collection->avg($valuePath)
        );
    }
}
