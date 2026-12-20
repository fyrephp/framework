<?php
declare(strict_types=1);

namespace Fyre\Storage;

use Fyre\Core\Attributes\SensitiveProperty;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Http\Stream;
use Fyre\Storage\Exceptions\StorageException;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use Throwable;

use function array_replace;
use function explode;
use function preg_match;
use function str_ends_with;
use function strlen;

/**
 * Stores files by relative key. Handlers provide streams and file metadata.
 */
abstract class Storage
{
    use DebugTrait;
    use MacroTrait;

    /**
     * @var array<string, mixed>
     */
    protected static array $defaults = [];

    /**
     * @var array<string, mixed>
     */
    #[SensitiveProperty]
    protected array $config;

    /**
     * Validates a slash-separated relative key without changing it.
     *
     * @param string $key The file key.
     *
     * @throws InvalidArgumentException If the key is invalid.
     */
    public static function validateKey(string $key): void
    {
        if (preg_match('/[\\\\:\x00-\x1f\x7f]/', $key)) {
            throw new InvalidArgumentException('Storage keys must be relative file paths.');
        }

        $segments = explode('/', $key);

        foreach ($segments as $segment) {
            if ($segment === '' || str_ends_with($segment, '.') || str_ends_with($segment, ' ')) {
                throw new InvalidArgumentException('Invalid storage key path segment.');
            }
        }
    }

    /**
     * Constructs a Storage handler.
     *
     * @param array<string, mixed> $options The handler options.
     */
    public function __construct(array $options = [])
    {
        $this->config = array_replace(self::$defaults, static::$defaults, $options);
    }

    /**
     * Copies a file within this storage handler.
     *
     * @param string $source The source key.
     * @param string $destination The destination key.
     * @param bool $overwrite Whether to replace an existing file.
     *
     * @throws StorageException If the file cannot be copied.
     */
    public function copy(string $source, string $destination, bool $overwrite = true): void
    {
        $stream = $this->readStream($source);

        try {
            $this->writeStream($destination, $stream, $overwrite);
        } finally {
            $stream->close();
        }
    }

    /**
     * Deletes a file if it exists.
     *
     * @param string $key The file key.
     *
     * @throws StorageException If the file cannot be deleted.
     */
    abstract public function delete(string $key): void;

    /**
     * Checks whether a file exists.
     *
     * @param string $key The file key.
     * @return bool Whether the file exists.
     */
    abstract public function exists(string $key): bool;

    /**
     * Returns the MIME type of a stored file.
     *
     * @param string $key The file key.
     * @return string The MIME type.
     *
     * @throws StorageException If the MIME type cannot be determined.
     */
    abstract public function mimeType(string $key): string;

    /**
     * Returns the last modification time of a stored file.
     *
     * @param string $key The file key.
     * @return int The Unix timestamp.
     *
     * @throws StorageException If the modification time cannot be determined.
     */
    abstract public function modifiedTime(string $key): int;

    /**
     * Copies a file and deletes the source only after a successful write.
     *
     * @param string $source The source key.
     * @param string $destination The destination key.
     * @param bool $overwrite Whether to replace an existing file.
     *
     * @throws InvalidArgumentException If both keys are the same.
     * @throws StorageException If the file cannot be moved.
     */
    public function move(string $source, string $destination, bool $overwrite = true): void
    {
        if ($source === $destination) {
            throw new InvalidArgumentException('Source and destination keys must be different.');
        }

        $this->copy($source, $destination, $overwrite);
        $this->delete($source);
    }

    /**
     * Reads an entire file.
     *
     * @param string $key The file key.
     * @return string The file contents.
     *
     * @throws StorageException If the file cannot be read.
     */
    public function read(string $key): string
    {
        $stream = $this->readStream($key);

        try {
            return $stream->getContents();
        } catch (Throwable $exception) {
            throw new StorageException('Failed to read the storage file.', 0, $exception);
        } finally {
            $stream->close();
        }
    }

    /**
     * Opens a file for reading. The caller closes the returned stream.
     *
     * @param string $key The file key.
     * @return StreamInterface The readable stream.
     *
     * @throws StorageException If the file cannot be opened.
     */
    abstract public function readStream(string $key): StreamInterface;

    /**
     * Returns the size of a stored file.
     *
     * @param string $key The file key.
     * @return int The size in bytes.
     *
     * @throws StorageException If the size cannot be determined.
     */
    abstract public function size(string $key): int;

    /**
     * Writes an entire file.
     *
     * @param string $key The file key.
     * @param string $contents The file contents.
     * @param bool $overwrite Whether to replace an existing file.
     *
     * @throws StorageException If the file cannot be written.
     */
    public function write(string $key, string $contents, bool $overwrite = true): void
    {
        $stream = Stream::createFromString($contents);

        try {
            if ($stream->getSize() !== strlen($contents)) {
                throw new StorageException('Failed to prepare file contents.');
            }

            $this->writeStream($key, $stream, $overwrite);
        } finally {
            $stream->close();
        }
    }

    /**
     * Writes from the current stream position without closing the stream.
     *
     * Handlers must publish only complete files and honor exclusive creation when
     * $overwrite is false, even if another writer creates the key concurrently.
     *
     * @param string $key The file key.
     * @param StreamInterface $stream The readable stream.
     * @param bool $overwrite Whether to replace an existing file.
     *
     * @throws StorageException If the file cannot be written.
     */
    abstract public function writeStream(string $key, StreamInterface $stream, bool $overwrite = true): void;
}
