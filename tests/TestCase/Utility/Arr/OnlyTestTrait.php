<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Arr;

use Fyre\Utility\Arr;

trait OnlyTestTrait
{
    public function testOnly(): void
    {
        $this->assertArraysAreIdentical(
            ['a' => 1, 'c' => 3],
            Arr::only(['a' => 1, 'b' => 2, 'c' => 3], ['a', 'c'])
        );
    }

    public function testOnlyStrictKeys(): void
    {
        $items = [1 => 'one', '01' => null, 2 => 'two'];

        $this->assertArraysAreIdentical(
            ['01' => null, 2 => 'two'],
            Arr::only($items, [2, '1', '01', 2])
        );
    }
}
