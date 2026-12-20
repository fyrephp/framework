<?php
declare(strict_types=1);

namespace Fyre\Queue;

use Fyre\Core\Attributes\SensitivePropertyArray;
use Fyre\Core\Container;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use InvalidArgumentException;
use Throwable;

use function array_replace;
use function bin2hex;
use function filter_var;
use function hash_equals;
use function hash_hmac;
use function is_int;
use function is_string;
use function random_bytes;
use function serialize;
use function strlen;
use function substr;
use function unserialize;

use const FILTER_VALIDATE_INT;

/**
 * Provides a base queue handler implementation.
 *
 * Queue handlers are responsible for pushing and popping {@see Message} instances and for
 * tracking basic queue statistics.
 */
abstract class Queue
{
    use DebugTrait;
    use MacroTrait;

    public const DEFAULT = 'default';

    protected const ID_LENGTH = 32;

    protected const SIGNATURE_LENGTH = 32;

    /**
     * @var array<string, mixed>
     */
    protected static array $defaults = [
        'signingKey' => null,
        'visibilityTimeout' => 300,
    ];

    /**
     * @var array<string, mixed>
     */
    #[SensitivePropertyArray(['signingKey'])]
    protected array $config;

    /**
     * Constructs a Queue.
     *
     * @param Container $container The Container.
     * @param array<string, mixed> $options The queue options.
     *
     * @throws InvalidArgumentException If a queue option is not valid.
     */
    public function __construct(
        protected Container $container,
        array $options = []
    ) {
        $this->config = array_replace(self::$defaults, static::$defaults, $options);

        $key = $this->config['signingKey'];

        if ($key !== null && (!is_string($key) || $key === '')) {
            throw new InvalidArgumentException('Queue option `signingKey` must be a non-empty string or null.');
        }

        $timeout = $this->config['visibilityTimeout'];

        if (is_string($timeout)) {
            $timeout = filter_var($timeout, FILTER_VALIDATE_INT);
        }

        if (!is_int($timeout) || $timeout <= 0) {
            throw new InvalidArgumentException('Queue option `visibilityTimeout` must be a positive integer.');
        }

        $this->config['visibilityTimeout'] = $timeout;
    }

    /**
     * Clears all items from the queue.
     *
     * @param string $queue The queue name.
     */
    abstract public function clear(string $queue = self::DEFAULT): void;

    /**
     * Marks a job as completed.
     *
     * @param Message $message The Message.
     */
    abstract public function complete(Message $message): void;

    /**
     * Discards a message without recording a result.
     *
     * @param Message $message The Message.
     */
    abstract public function discard(Message $message): void;

    /**
     * Marks a job as failed.
     *
     * @param Message $message The Message.
     * @param Throwable|null $exception The exception that caused the failure.
     * @return bool Whether the Message was retried.
     */
    abstract public function fail(Message $message, Throwable|null $exception = null): bool;

    /**
     * Forgets a failed message.
     *
     * @param string $id The failed message identifier.
     * @param string $queue The queue name.
     * @return bool Whether the failed message was forgotten.
     */
    abstract public function forgetFailed(string $id, string $queue = self::DEFAULT): bool;

    /**
     * Returns the failed messages.
     *
     * @param string $queue The queue name.
     * @return array<string, FailedMessage> The failed messages indexed by identifier.
     */
    abstract public function getFailed(string $queue = self::DEFAULT): array;

    /**
     * Pops the next message off the queue.
     *
     * @param string $queue The queue name.
     * @return Message|null The next message.
     */
    abstract public function pop(string $queue = self::DEFAULT): Message|null;

    /**
     * Pushes a job onto the queue.
     *
     * @param Message $message The Message.
     * @return bool Whether the Message was added to the queue.
     */
    abstract public function push(Message $message): bool;

    /**
     * Returns all the active queues.
     *
     * @return string[] The active queues.
     */
    abstract public function queues(): array;

    /**
     * Resets the queue statistics.
     *
     * @param string $queue The queue name.
     */
    abstract public function reset(string $queue = self::DEFAULT): void;

    /**
     * Retries a failed message.
     *
     * @param string $id The failed message identifier.
     * @param string $queue The queue name.
     * @return bool Whether the failed message was retried.
     */
    abstract public function retryFailed(string $id, string $queue = self::DEFAULT): bool;

    /**
     * Returns the statistics for a queue.
     *
     * @param string $queue The queue name.
     * @return array<string, int> The queue statistics.
     */
    abstract public function stats(string $queue = self::DEFAULT): array;

    /**
     * Signs the body together with its queue prefix, name and record header.
     *
     * @param string $body The serialized body.
     * @param string $queue The queue name.
     * @param string $header The message header or failure ID.
     * @return string The binary signature.
     */
    protected function createSignature(string $body, string $queue, string $header): string
    {
        $context = serialize([$this->config['prefix'] ?? null, $queue, $header]);

        return hash_hmac('sha256', $context.$body, $this->config['signingKey'], true);
    }

    /**
     * Serializes a queued or failed message and signs it when a key is configured.
     *
     * @param FailedMessage|Message $message The message.
     * @param string $queue The queue name.
     * @param string $header The message header or failure ID.
     * @return string The encoded payload.
     */
    protected function encodePayload(FailedMessage|Message $message, string $queue, string $header): string
    {
        $body = serialize($message);

        return $this->config['signingKey'] === null ?
            $body :
            $this->createSignature($body, $queue, $header).$body;
    }

    /**
     * Verifies and parses a retained failure.
     *
     * @param string $failure The encoded failure.
     * @param string $queue The queue name.
     * @param string $id The failure ID.
     * @return FailedMessage|null The failure, or null if it is not valid.
     */
    protected function readFailure(string $failure, string $queue, string $id): FailedMessage|null
    {
        if ($this->config['signingKey'] !== null && strlen($id) !== static::ID_LENGTH) {
            return null;
        }

        $body = $this->verifyPayload($failure, $queue, $id);

        return $body === null ?
            null :
            static::parseFailure($body);
    }

    /**
     * Verifies a payload before deserialization when signing is enabled.
     *
     * @param string $payload The encoded payload.
     * @param string $queue The queue name.
     * @param string $header The message header or failure ID.
     * @return string|null The serialized body, or null if verification fails.
     */
    protected function verifyPayload(string $payload, string $queue, string $header): string|null
    {
        if ($this->config['signingKey'] === null) {
            return $payload;
        }

        $signature = substr($payload, 0, static::SIGNATURE_LENGTH);
        $body = substr($payload, static::SIGNATURE_LENGTH);

        return hash_equals($this->createSignature($body, $queue, $header), $signature) ?
            $body :
            null;
    }

    /**
     * Generates a queue identifier.
     *
     * @return string The identifier.
     */
    protected static function generateId(): string
    {
        return random_bytes(16) |> bin2hex(...);
    }

    /**
     * Parses serialized failure data.
     *
     * @param string $failure The serialized failure data.
     * @return FailedMessage|null The failure data.
     */
    protected static function parseFailure(string $failure): FailedMessage|null
    {
        try {
            $failure = @unserialize($failure);
        } catch (Throwable) {
            return null;
        }

        return $failure instanceof FailedMessage ?
            $failure :
            null;
    }

    /**
     * Restores a message for the queue that reserved it.
     *
     * @param string $body The serialized message.
     * @param string $queue The queue name.
     * @return Message|null The message, or null if it cannot be restored.
     */
    protected static function parseMessage(string $body, string $queue): Message|null
    {
        try {
            $message = @unserialize($body);

            return $message instanceof Message && $message->getQueue() === $queue ? $message : null;
        } catch (Throwable) {
            return null;
        }
    }
}
