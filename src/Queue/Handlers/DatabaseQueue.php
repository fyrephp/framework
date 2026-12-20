<?php
declare(strict_types=1);

namespace Fyre\Queue\Handlers;

use Fyre\Core\Container;
use Fyre\DB\Connection;
use Fyre\DB\ConnectionManager;
use Fyre\DB\DbFeature;
use Fyre\DB\Expressions\AggregateExpression;
use Fyre\DB\Expressions\FunctionExpression;
use Fyre\DB\Expressions\LiteralExpression;
use Fyre\DB\Forge\Presets\QueueJobsPreset;
use Fyre\DB\Forge\Presets\QueueStatsPreset;
use Fyre\DB\Query;
use Fyre\Queue\FailedMessage;
use Fyre\Queue\Message;
use Fyre\Queue\Queue;
use InvalidArgumentException;
use Override;
use Throwable;
use WeakMap;

use function array_column;
use function base64_decode;
use function base64_encode;
use function hash;
use function max;
use function time;
use function unserialize;

/**
 * Stores queued jobs, reservations and terminal failures in a database.
 */
class DatabaseQueue extends Queue
{
    protected const RESERVATION_ATTEMPTS = 3;

    /**
     * @var array<string, mixed>
     */
    #[Override]
    protected static array $defaults = [
        'connectionKey' => ConnectionManager::DEFAULT,
    ];

    protected Connection $db;

    /**
     * @var WeakMap<Message, array{job_id: string, reservation: string}>
     */
    protected WeakMap $reservations;

    /**
     * Constructs a DatabaseQueue.
     *
     * @param Container $container The Container.
     * @param ConnectionManager $connectionManager The ConnectionManager.
     * @param array<string, mixed> $options The queue options.
     *
     * @throws InvalidArgumentException If a queue option is not valid.
     */
    public function __construct(Container $container, ConnectionManager $connectionManager, array $options = [])
    {
        parent::__construct($container, $options);

        $this->db = $connectionManager->use($this->config['connectionKey']);
        $this->reservations = new WeakMap();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function clear(string $queue = self::DEFAULT): void
    {
        $this->db
            ->delete()
            ->from(QueueJobsPreset::TABLE)
            ->where([
                'queue_id' => static::queueId($queue),
                'status !=' => 'failed',
            ])
            ->execute();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function complete(Message $message): void
    {
        if (!isset($this->reservations[$message])) {
            return;
        }

        $this->db->transactional(function() use ($message): bool {
            if (!$this->deleteReservation($this->reservations[$message])) {
                return false;
            }

            $this->increment(static::queueId($message->getQueue()), 'completed');

            return true;
        });

        unset($this->reservations[$message]);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function discard(Message $message): void
    {
        if (!isset($this->reservations[$message])) {
            return;
        }

        $this->deleteReservation($this->reservations[$message]);

        unset($this->reservations[$message]);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function fail(Message $message, Throwable|null $exception = null): bool
    {
        if (!isset($this->reservations[$message])) {
            return false;
        }

        $queue = $message->getQueue();
        $retry = $message->shouldRetry();

        $settled = $this->db->transactional(function() use ($queue, $message, $retry, $exception): bool {
            if ($retry) {
                if (!$this->deleteReservation($this->reservations[$message])) {
                    return false;
                }

                $this->increment(static::queueId($queue), 'failed');

                $this->insertMessage($message, max(0, $message->getRetryDelay()));

                return true;
            }

            $reservation = $this->reservations[$message];
            $failure = new FailedMessage($message, time(), $exception);
            $payload = $this->encodePayload($failure, $queue, $reservation['job_id']) |> base64_encode(...);

            $this->db
                ->update(QueueJobsPreset::TABLE)
                ->set([
                    'status' => 'failed',
                    'payload' => $payload,
                    'unique_hash' => null,
                    'reservation' => null,
                    'available_at' => null,
                ])
                ->where($reservation)
                ->execute();

            if ($this->db->affectedRows() !== 1) {
                return false;
            }

            $this->increment(static::queueId($queue), 'failed');

            return true;
        });

        unset($this->reservations[$message]);

        return $settled && $retry;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function forgetFailed(string $id, string $queue = self::DEFAULT): bool
    {
        $this->db
            ->delete()
            ->from(QueueJobsPreset::TABLE)
            ->where([
                'queue_id' => static::queueId($queue),
                'job_id' => $id,
                'status' => 'failed',
            ])
            ->execute();

        return $this->db->affectedRows() === 1;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getFailed(string $queue = self::DEFAULT): array
    {
        $rows = $this->db
            ->select([
                'job_id',
                'payload',
            ])
            ->from(QueueJobsPreset::TABLE)
            ->where([
                'queue_id' => static::queueId($queue),
                'status' => 'failed',
            ])
            ->orderBy([
                'id' => 'ASC',
            ])
            ->execute();

        $failures = [];

        foreach ($rows as $row) {
            $id = $row['job_id'];
            $failure = $this->decodeFailure($row['payload'], $queue, $id);

            if ($failure !== null) {
                $failures[$id] = $failure;
            }
        }

        return $failures;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function pop(string $queue = self::DEFAULT): Message|null
    {
        $reservation = static::generateId();
        $job = $this->reserve($queue, $reservation);

        if ($job === null) {
            return null;
        }

        $receipt = [
            'job_id' => (string) $job['job_id'],
            'reservation' => $reservation,
        ];

        $message = $this->decodeMessage($job, $queue);

        if ($message === null) {
            $this->deleteReservation($receipt);

            return null;
        }

        $this->reservations[$message] = $receipt;

        return $message;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function push(Message $message): bool
    {
        return $this->enqueue($message);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function queues(): array
    {
        return $this->db
            ->select('queue')
            ->from(QueueStatsPreset::TABLE)
            ->orderBy([
                'queue' => 'ASC',
            ])
            ->execute()
            ->all()
            |> array_column(?, 'queue');
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function reset(string $queue = self::DEFAULT): void
    {
        $this->db
            ->update(QueueStatsPreset::TABLE)
            ->set([
                'completed' => 0,
                'failed' => 0,
                'total' => 0,
            ])
            ->where([
                'queue_id' => static::queueId($queue),
            ])
            ->execute();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function retryFailed(string $id, string $queue = self::DEFAULT): bool
    {
        $row = $this->db
            ->select([
                'job_id',
                'payload',
            ])
            ->from(QueueJobsPreset::TABLE)
            ->where([
                'queue_id' => static::queueId($queue),
                'job_id' => $id,
                'status' => 'failed',
            ])
            ->execute()
            ->first();

        if ($row === null) {
            return false;
        }

        $failure = $this->decodeFailure($row['payload'], $queue, $row['job_id']);

        return $failure !== null && $this->enqueue($failure->getMessage(), $id);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function stats(string $queue = self::DEFAULT): array
    {
        $queueId = static::queueId($queue);

        $stats = $this->db
            ->select([
                'completed',
                'failed',
                'total',
            ])
            ->from(QueueStatsPreset::TABLE)
            ->where([
                'queue_id' => $queueId,
            ])
            ->execute()
            ->first();

        $counts = $this->db
            ->select([
                'status',
                'count' => static fn(Query $query): AggregateExpression => $query->func()->count(),
            ])
            ->from(QueueJobsPreset::TABLE)
            ->where([
                'queue_id' => $queueId,
            ])
            ->groupBy('status')
            ->execute()
            ->all()
            |> array_column(?, 'count', 'status');

        return [
            'queued' => (int) ($counts['queued'] ?? 0),
            'delayed' => (int) ($counts['delayed'] ?? 0),
            'completed' => (int) ($stats['completed'] ?? 0),
            'failed' => (int) ($stats['failed'] ?? 0),
            'total' => (int) ($stats['total'] ?? 0),
        ];
    }

    /**
     * Decodes a stored failure.
     *
     * @param string $payload The stored payload.
     * @param string $queue The queue name.
     * @param string $id The job identifier.
     * @return FailedMessage|null The failed message.
     */
    protected function decodeFailure(string $payload, string $queue, string $id): FailedMessage|null
    {
        $data = base64_decode($payload, true);

        return $data === false ? null : $this->readFailure($data, $queue, $id);
    }

    /**
     * Decodes a reserved job.
     *
     * @param array<string, mixed> $job The job row.
     * @param string $queue The queue name.
     * @return Message|null The queued message.
     */
    protected function decodeMessage(array $job, string $queue): Message|null
    {
        $payload = base64_decode($job['payload'], true);

        if ($payload === false) {
            return null;
        }

        $header = $job['job_id'].($job['unique_hash'] ?? '');
        $body = $this->verifyPayload($payload, $queue, $header);

        if ($body === null) {
            return null;
        }

        try {
            $message = @unserialize($body);
        } catch (Throwable) {
            return null;
        }

        return $message instanceof Message && $message->getQueue() === $queue ? $message : null;
    }

    /**
     * Deletes a job only while this worker owns the reservation.
     *
     * @param array{job_id: string, reservation: string} $receipt The reservation details.
     * @return bool Whether the reservation was deleted.
     */
    protected function deleteReservation(array $receipt): bool
    {
        $this->db
            ->delete()
            ->from(QueueJobsPreset::TABLE)
            ->where($receipt)
            ->execute();

        return $this->db->affectedRows() === 1;
    }

    /**
     * Atomically enqueues a message and consumes its retained failure, if supplied.
     *
     * @param Message $message The message.
     * @param string|null $failureId The previous failure identifier.
     * @return bool Whether the message was enqueued.
     */
    protected function enqueue(Message $message, string|null $failureId = null): bool
    {
        if ($message->isExpired()) {
            return false;
        }

        $queue = $message->getQueue();
        $queueId = static::queueId($queue);

        return $this->db->transactional(function() use ($message, $queue, $queueId, $failureId): bool {
            // Lock the queue's counter row before checking uniqueness or consuming a failure.
            $this->db
                ->upsert('queue_id')
                ->into(QueueStatsPreset::TABLE)
                ->values([
                    [
                        'queue_id' => $queueId,
                        'queue' => $queue,
                    ],
                ])
                ->execute();

            if ($failureId !== null && !$this->forgetFailed($failureId, $queue)) {
                return false;
            }

            if ($message->isUnique()) {
                $existing = $this->db
                    ->select('id')
                    ->from(QueueJobsPreset::TABLE)
                    ->where([
                        'queue_id' => $queueId,
                        'unique_hash' => $message->getHash(),
                    ])
                    ->execute()
                    ->first();

                if ($existing !== null) {
                    return false;
                }
            }

            $delay = max(0, ($message->getAfter() ?? 0) - time());

            $this->insertMessage($message, $delay);

            return true;
        });
    }

    /**
     * Increments a counter within the current transaction.
     *
     * @param string $queueId The queue identifier.
     * @param 'completed'|'failed'|'total' $counter The counter name.
     */
    protected function increment(string $queueId, string $counter): void
    {
        $this->db
            ->update(QueueStatsPreset::TABLE)
            ->set([
                $counter => new LiteralExpression($counter.' + 1'),
            ])
            ->where([
                'queue_id' => $queueId,
            ])
            ->execute();
    }

    /**
     * Inserts a new delivery attempt.
     *
     * @param Message $message The message.
     * @param int $delay The delay in seconds.
     */
    protected function insertMessage(Message $message, int $delay): void
    {
        $queue = $message->getQueue();
        $queueId = static::queueId($queue);
        $id = static::generateId();
        $uniqueHash = $message->isUnique() ? $message->getHash() : null;
        $payload = $this->encodePayload($message, $queue, $id.($uniqueHash ?? '')) |> base64_encode(...);

        $this->db
            ->insert()
            ->into(QueueJobsPreset::TABLE)
            ->values([
                [
                    'queue_id' => $queueId,
                    'job_id' => $id,
                    'payload' => $payload,
                    'unique_hash' => $uniqueHash,
                    'status' => $delay > 0 ? 'delayed' : 'queued',
                    'available_at' => static fn(Query $query): FunctionExpression => $query->func()->dateAdd(
                        $query->func()->now(),
                        $delay,
                        'second'
                    ),
                ],
            ])
            ->execute();

        if ($delay === 0) {
            $this->increment($queueId, 'total');
        }
    }

    /**
     * Returns the earliest available job, including expired reservations.
     *
     * @param string $queue The queue name.
     * @param bool $lock Whether to lock the row for this transaction.
     * @return array<string, mixed>|null The next available job.
     */
    protected function nextJob(string $queue, bool $lock = false): array|null
    {
        $query = $this->db
            ->select()
            ->from(QueueJobsPreset::TABLE)
            ->where([
                'queue_id' => static::queueId($queue),
                'available_at <=' => static fn(Query $query): FunctionExpression => $query->func()->now(),
            ])
            ->orderBy([
                'available_at' => 'ASC',
                'id' => 'ASC',
            ])
            ->limit(1);

        if ($lock) {
            $query->epilog('FOR UPDATE SKIP LOCKED');
        }

        return $query->execute()->first();
    }

    /**
     * Reserves the next job and counts its delivery in the same transaction.
     *
     * @param string $queue The queue name.
     * @param string $reservation The new reservation token.
     * @return array<string, mixed>|null The reserved job.
     */
    protected function reserve(string $queue, string $reservation): array|null
    {
        if ($this->db->supports(DbFeature::SkipLocked)) {
            $this->db->begin();
            $rollback = true;

            try {
                $job = $this->nextJob($queue, lock: true);

                if ($job === null || !$this->updateReservation($job, $reservation)) {
                    return null;
                }

                $this->db->commit();
                $rollback = false;

                return $job;
            } finally {
                if ($rollback) {
                    $this->db->rollback();
                }
            }
        }

        // Select before writing so SQLite never has to upgrade a read lock.
        for ($attempt = 0; $attempt < static::RESERVATION_ATTEMPTS; $attempt++) {
            $job = $this->nextJob($queue);

            if ($job === null) {
                return null;
            }

            if ($this->db->transactional(fn(): bool => $this->updateReservation($job, $reservation))) {
                return $job;
            }
        }

        return null;
    }

    /**
     * Updates a delivery only if another worker has not already reserved it.
     *
     * @param array<string, mixed> $job The selected job.
     * @param string $reservation The new reservation token.
     * @return bool Whether this worker reserved the job.
     */
    protected function updateReservation(array $job, string $reservation): bool
    {
        $this->db
            ->update(QueueJobsPreset::TABLE)
            ->set([
                'status' => 'reserved',
                'reservation' => $reservation,
                'available_at' => fn(Query $query): FunctionExpression => $query->func()->dateAdd(
                    $query->func()->now(),
                    $this->config['visibilityTimeout'],
                    'second'
                ),
            ])
            ->where([
                'job_id' => $job['job_id'],
                'available_at' => $job['available_at'],
            ])
            ->execute();

        if ($this->db->affectedRows() !== 1) {
            return false;
        }

        if ($job['status'] !== 'queued') {
            $this->increment($job['queue_id'], 'total');
        }

        return true;
    }

    /**
     * Returns a case-sensitive queue identifier independent of the database collation.
     *
     * @param string $queue The queue name.
     * @return string The queue identifier.
     */
    protected static function queueId(string $queue): string
    {
        return hash('sha256', $queue);
    }
}
