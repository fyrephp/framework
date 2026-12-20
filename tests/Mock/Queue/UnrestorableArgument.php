<?php
declare(strict_types=1);

namespace Tests\Mock\Queue;

use RuntimeException;

class UnrestorableArgument
{
    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new RuntimeException('Cannot restore the job argument.');
    }
}
