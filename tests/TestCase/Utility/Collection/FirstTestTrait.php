<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Collection;

use Fyre\Utility\Collection;

trait FirstTestTrait
{
    public function testFirst(): void
    {
        $this->assertSame(
            1,
            Collection::range(1, 10)->first()
        );
    }

    public function testFirstArray(): void
    {
        $collection = new Collection(['a' => 1, 'b' => 2]);

        $this->assertSame(1, $collection->first());
    }

    public function testFirstEmpty(): void
    {
        $this->assertNull(
            Collection::empty()->first()
        );
    }
}
