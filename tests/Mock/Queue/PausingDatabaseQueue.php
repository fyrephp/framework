<?php
declare(strict_types=1);

namespace Tests\Mock\Queue;

use Fiber;
use Fyre\Queue\FailedMessage;
use Fyre\Queue\Handlers\DatabaseQueue;
use Override;

class PausingDatabaseQueue extends DatabaseQueue
{
    protected bool $paused = false;

    /**
     * Pauses after the first selection so another worker can reserve a job.
     */
    #[Override]
    protected function nextJob(string $queue, bool $lock = false): array|null
    {
        $job = parent::nextJob($queue, $lock);

        if ($job !== null && !$this->paused) {
            $this->paused = true;

            Fiber::suspend();
        }

        return $job;
    }

    /**
     * Pauses a manual retry after reading the retained failure.
     */
    #[Override]
    protected static function parseFailure(string $failure): FailedMessage|null
    {
        Fiber::suspend();

        return parent::parseFailure($failure);
    }
}
