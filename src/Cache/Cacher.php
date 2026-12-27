<?php
declare(strict_types=1);

namespace Fyre\Cache;

use Closure;
use DateInterval;
use DateTimeImmutable;
use Fyre\Cache\Exceptions\CacheException;
use Fyre\Cache\Exceptions\InvalidArgumentException;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Utility\Collection;
use Generator;
use Override;
use Psr\SimpleCache\CacheInterface;
use stdClass;

use function array_replace;
use function is_int;
use function sprintf;
use function strpbrk;

/**
 * Provides a base Cacher implementation.
 */
abstract class Cacher implements CacheInterface
{
    use DebugTrait;
    use MacroTrait;

    protected const READ_BATCH_SIZE = 256;

    /**
     * @var array<string, mixed>
     */
    protected static array $defaults = [
        'expire' => null,
        'prefix' => '',
    ];

    /**
     * @var array<string, mixed>
     */
    protected array $config;

    /**
     * Constructs a Cacher.
     *
     * @param array<string, mixed> $options The Cacher options.
     */
    public function __construct(array $options = [])
    {
        $this->config = array_replace(self::$defaults, static::$defaults, $options);
    }

    /**
     * Decrements a cache value.
     *
     * @param string $key The cache key.
     * @param int $amount The amount to decrement.
     * @return false|int The new value.
     */
    public function decrement(string $key, int $amount = 1): false|int
    {
        return $this->increment($key, -$amount);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $result = true;
        foreach ($keys as $key) {
            if (!$this->delete($key)) {
                $result = false;
            }
        }

        return $result;
    }

    /**
     * Returns the config.
     *
     * @return array<string, mixed> The config.
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $results = [];

        foreach ($keys as $key) {
            $results[$key] = $this->get($key, $default);
        }

        return $results;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function has(string $key): bool
    {
        $test = new stdClass();

        return $this->get($key, $test) !== $test;
    }

    /**
     * Increments a cache value.
     *
     * @param string $key The cache key.
     * @param int $amount The amount to increment.
     * @return false|int The new value.
     */
    abstract public function increment(string $key, int $amount = 1): false|int;

    /**
     * Invalidates a cache tag.
     *
     * @param string $tag The tag.
     * @return bool Whether the tag version was updated.
     */
    public function invalidateTag(string $tag): bool
    {
        return $this->setValue(
            TaggedCacher::tagKey($tag) |> $this->prepareKey(...),
            TaggedCacher::generateToken(),
            null
        );
    }

    /**
     * Invalidates multiple cache tags.
     *
     * @param string[] $tags The tags.
     * @return bool Whether all tag versions were updated.
     */
    public function invalidateTags(array $tags): bool
    {
        $result = true;

        foreach ($tags as $tag) {
            if (!$this->invalidateTag($tag)) {
                $result = false;
            }
        }

        return $result;
    }

    /**
     * Creates a cache lock.
     *
     * @param string $key The lock key.
     * @param int $expires The lock lifetime in seconds.
     * @return Lock The new Lock.
     */
    abstract public function lock(string $key, int $expires = 30): Lock;

    /**
     * Retrieves an item from the cache, or saves a new value if it does not exist.
     *
     * @param string $key The cache key.
     * @param Closure $callback The callback to generate the value.
     * @param DateInterval|int|null $expire The number of seconds the value will be valid, or a DateInterval TTL.
     * @return mixed The cached value.
     */
    public function remember(string $key, Closure $callback, DateInterval|int|null $expire = null): mixed
    {
        $test = new stdClass();

        $value = $this->get($key, $test);

        if ($value !== $test) {
            return $value;
        }

        $value = $callback();

        $this->set($key, $value, $expire);

        return $value;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function set(string $key, mixed $value, DateInterval|int|null $expire = null): bool
    {
        $expires = $this->getExpires($expire);
        $preparedKey = $this->prepareKey($key);

        if ($expires !== null && $expires <= 0) {
            $this->delete($key);

            return true;
        }

        return $this->setValue(
            $preparedKey,
            $value,
            $expires
        );
    }

    /**
     * {@inheritDoc}
     *
     * @param iterable<string, mixed> $values The values to set.
     */
    #[Override]
    public function setMultiple(iterable $values, DateInterval|int|null $expire = null): bool
    {
        foreach ($values as $key => $value) {
            if (!$this->set($key, $value, $expire)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks whether locks can coordinate workers using the same cache backend.
     *
     * @return bool Whether the handler supports shared locks.
     */
    public function supportsSharedLocks(): bool
    {
        return false;
    }

    /**
     * Executes a callback while holding a cache lock.
     *
     * @template T
     *
     * @param string $key The lock key.
     * @param Closure(): T $callback The callback.
     * @param int $expires The lock lifetime in seconds.
     * @param float $wait The maximum number of seconds to wait.
     * @return T The callback result.
     *
     * @throws CacheException If the lock could not be acquired.
     */
    public function synchronized(
        string $key,
        Closure $callback,
        int $expires = 30,
        float $wait = 0
    ): mixed {
        $lock = $this->lock($key, $expires);

        if (!$lock->acquire($wait)) {
            throw new CacheException(sprintf(
                'Cache lock `%s` could not be acquired.',
                $key
            ));
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * Creates a tagged cache wrapper.
     *
     * @param string|string[] $tags The tags.
     * @return TaggedCacher The tagged cache wrapper.
     */
    public function tags(array|string $tags): TaggedCacher
    {
        return new TaggedCacher($this, (array) $tags);
    }

    /**
     * Returns the expiration interval in seconds.
     *
     * @param DateInterval|int|null $expire The number of seconds the value will be valid, or a DateInterval TTL.
     * @return int|null The expiration interval in seconds or null when no expiration is set.
     */
    protected function getExpires(DateInterval|int|null $expire): int|null
    {
        if ($expire === null) {
            return $this->config['expire'];
        }

        if (is_int($expire)) {
            return $expire;
        }

        $start = new DateTimeImmutable();
        $end = $start->add($expire);

        return $end->getTimestamp() - $start->getTimestamp();
    }

    /**
     * Prepares keys in batches while preserving their original names.
     *
     * @param iterable<string> $keys The cache keys.
     * @return Collection<int, array<string, string>> The key batches.
     */
    protected function keyBatches(iterable $keys): Collection
    {
        return new Collection(function() use ($keys): Generator {
            foreach ($keys as $key) {
                yield $key => $this->prepareKey($key);
            }
        })->chunk(static::READ_BATCH_SIZE, preserveKeys: true);
    }

    /**
     * Returns the real cache key.
     *
     * @param string $key The cache key.
     * @return string The real cache key with the configured prefix applied.
     *
     * @throws InvalidArgumentException If the cache key is not valid.
     */
    protected function prepareKey(string $key): string
    {
        if (strpbrk($key, '{}()/\@:') !== false) {
            throw new InvalidArgumentException(sprintf(
                'Cache key `%s` is not valid.',
                $key
            ));
        }

        return $this->config['prefix'].$key;
    }

    /**
     * Returns the real cache lock key.
     *
     * @param string $key The lock key.
     * @return string The real lock key with the configured prefix applied.
     *
     * @throws InvalidArgumentException If the cache key is not valid.
     */
    protected function prepareLockKey(string $key): string
    {
        return $this->prepareKey('__lock__.'.$key);
    }

    /**
     * Stores a value using a prepared cache key.
     *
     * @param string $key The prepared cache key.
     * @param mixed $value The cache value.
     * @param int|null $expires The expiration interval in seconds.
     * @return bool Whether the value was cached.
     */
    abstract protected function setValue(string $key, mixed $value, int|null $expires): bool;
}
