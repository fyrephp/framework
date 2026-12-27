<?php
declare(strict_types=1);

namespace Tests\TestCase\Queue\Shared;

use Fiber;
use Fyre\Core\Config;
use Fyre\Core\Container;
use Fyre\DB\Connection;
use Fyre\DB\ConnectionManager;
use Fyre\DB\DbFeature;
use Fyre\DB\Forge\Presets\QueueJobsPreset;
use Fyre\DB\Forge\Presets\QueueStatsPreset;
use Fyre\Queue\FailedMessage;
use Fyre\Queue\Handlers\DatabaseQueue;
use Fyre\Queue\Message;
use Fyre\Queue\Queue;
use Fyre\Queue\QueueManager;
use Fyre\Queue\Worker;
use InvalidArgumentException;
use Override;
use RuntimeException;
use Tests\Mock\Jobs\MockJob;
use Tests\Mock\Queue\PausingDatabaseQueue;
use Tests\Mock\Queue\UnrestorableArgument;
use Tests\TestCase\Shared\DatabaseLifecycleTrait;

use function array_key_first;
use function sort;
use function time;

trait DatabaseQueueTestTrait
{
    use DatabaseLifecycleTrait;

    protected Container $container;

    protected Connection $db;

    protected Queue $otherQueue;

    protected Queue $queue;

    protected QueueManager $queueManager;

    public function testClearReservations(): void
    {
        $message = new Message([
            'className' => MockJob::class,
            'unique' => true,
        ]);

        $this->assertTrue(
            $this->queue->push($message)
        );

        $reserved = $this->queue->pop();

        $this->assertInstanceOf(
            Message::class,
            $reserved
        );

        $this->otherQueue->clear();

        $this->assertTrue(
            $this->otherQueue->push($message)
        );

        $this->queue->complete($reserved);

        $this->assertSame(
            0,
            $this->queue->stats()['completed']
        );

        $this->assertSame(
            1,
            $this->queue->stats()['queued']
        );

        $this->assertFalse(
            $this->queue->push($message)
        );
    }

    public function testConcurrentReservations(): void
    {
        $this->queueManager->push(MockJob::class, ['test' => 1]);
        $this->queueManager->push(MockJob::class, ['test' => 2]);

        $queue = $this->queueManager->use('pausing');
        $pending = new Fiber($queue->pop(...));
        $pending->start();

        $this->assertTrue(
            $pending->isSuspended()
        );

        $other = $this->otherQueue->pop();

        $pending->resume();
        $reserved = $pending->getReturn();

        $this->assertInstanceOf(
            Message::class,
            $other
        );

        $this->assertInstanceOf(
            Message::class,
            $reserved
        );

        // With row locks the paused worker already owns the first job.
        [$first, $second] = $this->db->supports(DbFeature::SkipLocked) ?
            [$reserved, $other] :
            [$other, $reserved];

        $this->assertArraysAreIdentical(
            ['test' => 1],
            $first->getConfig()['arguments']
        );

        $this->assertArraysAreIdentical(
            ['test' => 2],
            $second->getConfig()['arguments']
        );

        $this->assertNull(
            $this->queue->pop()
        );

        $this->otherQueue->complete($other);
        $queue->complete($reserved);

        $this->assertSame(
            2,
            $this->queue->stats()['completed']
        );
    }

    public function testDelayedUniqueMessage(): void
    {
        $message = new Message([
            'className' => MockJob::class,
            'delay' => 60,
            'unique' => true,
        ]);

        $this->assertTrue(
            $this->queue->push($message)
        );

        $this->assertFalse(
            $this->otherQueue->push($message)
        );

        $this->assertNull(
            $this->queue->pop()
        );

        $this->assertSame(
            1,
            $this->queue->stats()['delayed']
        );

        $this->assertSame(
            0,
            $this->queue->stats()['total']
        );

        $this->db
            ->update(QueueJobsPreset::TABLE)
            ->set([
                'available_at' => '2000-01-01 00:00:00',
            ])
            ->execute();

        $reserved = $this->queue->pop();

        $this->assertInstanceOf(
            Message::class,
            $reserved
        );

        $this->assertSame(
            1,
            $this->queue->stats()['total']
        );

        $this->assertFalse(
            $this->otherQueue->push($message)
        );

        $this->queue->discard($reserved);

        $this->assertTrue(
            $this->otherQueue->push($message)
        );
    }

    public function testExpiredMessage(): void
    {
        $this->assertFalse(
            $this->queueManager->enqueue(MockJob::class, [], ['before' => time() - 1])
        );

        $this->assertNull(
            $this->queue->pop()
        );
    }

    public function testFailRetainsException(): void
    {
        $this->queueManager->push(MockJob::class, [], ['retry' => false]);

        $message = $this->queue->pop();

        $this->assertInstanceOf(
            Message::class,
            $message
        );

        $this->assertFalse(
            $this->queue->fail($message, new RuntimeException('Test failure.'))
        );

        $failures = $this->otherQueue->getFailed();

        $this->assertCount(
            1,
            $failures
        );

        $id = array_key_first($failures);

        $this->assertIsString(
            $id
        );

        $this->assertMatchesRegularExpression(
            '/^[a-f0-9]{32}$/',
            $id
        );

        $failure = $failures[$id];

        $this->assertInstanceOf(
            FailedMessage::class,
            $failure
        );

        $this->assertSame(
            RuntimeException::class,
            $failure->getExceptionClass()
        );

        $this->assertArraysAreIdentical(
            $message->getConfig(),
            $failure->getMessage()->getConfig()
        );
    }

    public function testForgetFailed(): void
    {
        $this->queueManager->push(MockJob::class, [], ['retry' => false]);

        $message = $this->queue->pop();

        $this->assertInstanceOf(
            Message::class,
            $message
        );

        $this->assertFalse(
            $this->queue->fail($message)
        );

        $id = $this->queue->getFailed() |> array_key_first(...);

        $this->assertIsString(
            $id
        );

        $this->queue->clear();
        $this->queue->reset();

        $failures = $this->queue->getFailed();

        $this->assertSame(
            0,
            $this->queue->stats()['failed']
        );

        $this->assertArrayHasKey(
            $id,
            $failures
        );

        $this->assertNull(
            $failures[$id]->getExceptionClass()
        );

        $this->assertTrue(
            $this->queue->forgetFailed($id)
        );

        $this->assertFalse(
            $this->queue->forgetFailed($id)
        );

        $this->assertSame(
            [],
            $this->queue->getFailed()
        );
    }

    public function testInvalidSigningKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Queue option `signingKey` must be a non-empty string or null.');

        $this->queueManager->build([
            'className' => DatabaseQueue::class,
            'signingKey' => '',
        ]);
    }

    public function testInvalidVisibilityTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Queue option `visibilityTimeout` must be a positive integer.');

        $this->queueManager->build([
            'className' => DatabaseQueue::class,
            'visibilityTimeout' => 0,
        ]);
    }

    public function testPopDiscardsUnrestorableMessage(): void
    {
        $message = new Message([
            'className' => MockJob::class,
            'arguments' => [new UnrestorableArgument()],
            'unique' => true,
        ]);

        $this->assertTrue(
            $this->queue->push($message)
        );

        $this->assertNull(
            $this->queue->pop()
        );

        $this->assertTrue(
            $this->queue->push($message)
        );
    }

    public function testPushRollback(): void
    {
        $this->db->begin();

        try {
            $this->assertTrue(
                $this->queueManager->enqueue(MockJob::class)
            );

            $this->assertSame(
                1,
                $this->queue->stats()['queued']
            );
        } finally {
            $this->db->rollback();
        }

        $this->assertNull(
            $this->otherQueue->pop()
        );

        $this->assertSame(
            0,
            $this->otherQueue->stats()['total']
        );
    }

    public function testQueueIsolation(): void
    {
        $this->queueManager->push(MockJob::class, [], ['queue' => 'Mail', 'unique' => true]);
        $this->queueManager->push(MockJob::class, [], ['queue' => 'mail', 'unique' => true]);

        $queues = $this->queue->queues();

        sort($queues);

        $this->assertArraysAreIdentical(
            ['Mail', 'mail'],
            $queues
        );

        $this->queue->clear('mail');

        $this->assertNull(
            $this->queue->pop('mail')
        );

        $this->assertSame(
            1,
            $this->queue->stats('mail')['total']
        );

        $this->assertSame(
            1,
            $this->queue->stats('Mail')['queued']
        );
    }

    public function testReservationReleased(): void
    {
        $this->queueManager->push(MockJob::class, [], ['unique' => true]);

        $first = $this->queue->pop();

        $this->assertInstanceOf(
            Message::class,
            $first
        );

        $this->assertNull(
            $this->otherQueue->pop()
        );

        $this->db
            ->update(QueueJobsPreset::TABLE)
            ->set([
                'available_at' => '2000-01-01 00:00:00',
            ])
            ->execute();

        $second = $this->otherQueue->pop();

        $this->assertInstanceOf(
            Message::class,
            $second
        );

        $this->assertFalse(
            $this->queue->fail($first)
        );

        $this->assertFalse(
            $this->queueManager->enqueue(MockJob::class, [], ['unique' => true])
        );

        $this->otherQueue->complete($second);

        $this->assertArraysAreIdentical(
            [
                'queued' => 0,
                'delayed' => 0,
                'completed' => 1,
                'failed' => 0,
                'total' => 2,
            ],
            $this->queue->stats()
        );
    }

    public function testRetryFailed(): void
    {
        $this->queueManager->push(MockJob::class, [], [
            'method' => 'error',
            'maxRetries' => 2,
            'unique' => true,
        ]);

        $worker = $this->container->build(Worker::class);

        $this->assertTrue(
            $worker->runOnce()
        );

        $this->assertTrue(
            $worker->runOnce()
        );

        $id = $this->otherQueue->getFailed() |> array_key_first(...);

        $this->assertIsString(
            $id
        );

        $this->assertTrue(
            $this->otherQueue->retryFailed($id)
        );

        $this->assertSame(
            [],
            $this->queue->getFailed()
        );

        // A manual retry starts with a fresh retry count.
        $this->assertTrue(
            $worker->runOnce()
        );

        $this->assertSame(
            1,
            $this->queue->stats()['queued']
        );

        $this->assertSame(
            [],
            $this->queue->getFailed()
        );
    }

    public function testRetryFailedConcurrently(): void
    {
        $this->queueManager->push(MockJob::class, [], ['retry' => false]);

        $message = $this->queue->pop();

        $this->assertInstanceOf(
            Message::class,
            $message
        );

        $this->assertFalse(
            $this->queue->fail($message)
        );

        $id = $this->queue->getFailed() |> array_key_first(...);

        $this->assertIsString(
            $id
        );

        $queue = $this->queueManager->use('pausing');
        $pending = new Fiber(static fn(): bool => $queue->retryFailed($id));
        $pending->start();

        $this->assertTrue(
            $pending->isSuspended()
        );

        $this->assertTrue(
            $this->otherQueue->retryFailed($id)
        );

        $pending->resume();

        $this->assertFalse(
            $pending->getReturn()
        );

        $this->assertSame(
            1,
            $this->queue->stats()['queued']
        );

        $this->assertSame(
            [],
            $this->queue->getFailed()
        );
    }

    public function testRetryFailedWithDuplicateUniqueMessage(): void
    {
        $message = new Message([
            'className' => MockJob::class,
            'retry' => false,
            'unique' => true,
        ]);

        $this->assertTrue(
            $this->queue->push($message)
        );

        $reserved = $this->queue->pop();

        $this->assertInstanceOf(
            Message::class,
            $reserved
        );

        $this->assertFalse(
            $this->queue->fail($reserved)
        );

        $id = $this->queue->getFailed() |> array_key_first(...);

        $this->assertIsString(
            $id
        );

        $this->assertTrue(
            $this->otherQueue->push($message)
        );

        $this->assertFalse(
            $this->queue->retryFailed($id)
        );

        $this->assertArrayHasKey(
            $id,
            $this->queue->getFailed()
        );

        $this->assertSame(
            1,
            $this->queue->stats()['queued']
        );
    }

    public function testRetryGoesBehindWaitingJobs(): void
    {
        $this->queueManager->push(MockJob::class, ['id' => 1]);
        $this->queueManager->push(MockJob::class, ['id' => 2]);

        $first = $this->queue->pop();

        $this->assertInstanceOf(
            Message::class,
            $first
        );

        $this->assertTrue(
            $this->queue->fail($first)
        );

        $this->assertFalse(
            $this->queue->fail($first)
        );

        $second = $this->queue->pop();
        $retry = $this->queue->pop();

        $this->assertInstanceOf(
            Message::class,
            $second
        );

        $this->assertInstanceOf(
            Message::class,
            $retry
        );

        $this->assertSame(
            ['id' => 2],
            $second->getConfig()['arguments']
        );

        $this->assertSame(
            ['id' => 1],
            $retry->getConfig()['arguments']
        );

        $this->queue->complete($second);
        $this->queue->discard($retry);

        $this->assertArraysAreIdentical(
            [
                'queued' => 0,
                'delayed' => 0,
                'completed' => 1,
                'failed' => 1,
                'total' => 3,
            ],
            $this->queue->stats()
        );
    }

    public function testSignedFailureRejectsDifferentKey(): void
    {
        $other = $this->queueManager->use('differentKey');

        $this->queueManager->push(MockJob::class, [], ['retry' => false]);

        $message = $this->queue->pop();

        $this->assertInstanceOf(
            Message::class,
            $message
        );

        $this->assertFalse(
            $this->queue->fail($message)
        );

        $id = $this->queue->getFailed() |> array_key_first(...);

        $this->assertIsString(
            $id
        );

        $this->assertSame(
            [],
            $other->getFailed()
        );

        $this->assertFalse(
            $other->retryFailed($id)
        );

        $this->assertTrue(
            $this->queue->retryFailed($id)
        );
    }

    public function testSignedMessageRejectsDifferentKey(): void
    {
        $this->queueManager->push(MockJob::class);

        $other = $this->queueManager->use('differentKey');

        $this->assertNull(
            $other->pop()
        );

        $this->assertNull(
            $this->queue->pop()
        );
    }

    public function testWorkerImmediateRetry(): void
    {
        $this->queueManager->push(MockJob::class, [], [
            'method' => 'fail',
            'maxRetries' => 2,
        ]);

        $worker = $this->container->build(Worker::class);

        $this->assertTrue(
            $worker->runOnce()
        );

        $this->assertSame(
            1,
            $this->queue->stats()['queued']
        );

        $this->assertTrue(
            $worker->runOnce()
        );

        $this->assertFalse(
            $worker->runOnce()
        );

        $this->assertCount(
            1,
            $this->queue->getFailed()
        );

        $this->assertSame(
            2,
            $this->queue->stats()['failed']
        );

        $this->assertSame(
            2,
            $this->queue->stats()['total']
        );
    }

    public function testWorkerRetryBackoff(): void
    {
        $this->queueManager->push(MockJob::class, [], [
            'method' => 'error',
            'maxRetries' => 2,
            'backoff' => 60,
            'unique' => true,
        ]);

        $worker = $this->container->build(Worker::class);

        $this->assertTrue(
            $worker->runOnce()
        );

        $this->assertFalse(
            $worker->runOnce()
        );

        $this->assertSame(
            1,
            $this->queue->stats()['delayed']
        );

        $this->assertSame(
            [],
            $this->queue->getFailed()
        );

        $this->db
            ->update(QueueJobsPreset::TABLE)
            ->set([
                'available_at' => '2000-01-01 00:00:00',
            ])
            ->execute();

        $this->assertTrue(
            $worker->runOnce()
        );

        $this->assertCount(
            1,
            $this->otherQueue->getFailed()
        );

        $this->assertSame(
            2,
            $this->queue->stats()['failed']
        );

        $this->assertSame(
            2,
            $this->queue->stats()['total']
        );
    }

    protected static function clearSchema(Connection $db): void
    {
        $db->query('DROP TABLE IF EXISTS fyre__queue_jobs');
        $db->query('DROP TABLE IF EXISTS fyre__queue_stats');
    }

    protected static function createSchema(Connection $db): void
    {
        $container = static::buildContainer();
        $container->use(QueueJobsPreset::class)->check($db);
        $container->use(QueueStatsPreset::class)->check($db);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->container = static::buildContainer();
        $this->db = $this->container->use(ConnectionManager::class)->use();

        $this->db->truncate(QueueJobsPreset::TABLE);
        $this->db->truncate(QueueStatsPreset::TABLE);

        $options = [
            'className' => DatabaseQueue::class,
            'signingKey' => 'test-key',
        ];

        $this->container->use(Config::class)->set('Queue', [
            'default' => $options,
            'other' => [
                ...$options,
                'connectionKey' => 'other',
            ],
            'differentKey' => [
                ...$options,
                'signingKey' => 'another-key',
            ],
            'pausing' => [
                ...$options,
                'className' => PausingDatabaseQueue::class,
            ],
        ]);

        $this->queueManager = $this->container->use(QueueManager::class);
        $this->queue = $this->queueManager->use();
        $this->otherQueue = $this->queueManager->use('other');
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->db->disconnect();
        $this->container->use(ConnectionManager::class)->use('other')->disconnect();
    }
}
