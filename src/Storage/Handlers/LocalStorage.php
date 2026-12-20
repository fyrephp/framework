<?php
declare(strict_types=1);

namespace Fyre\Storage\Handlers;

use finfo;
use Fyre\Core\Attributes\SensitiveProperty;
use Fyre\Http\Stream;
use Fyre\Storage\Exceptions\StorageException;
use Fyre\Storage\Storage;
use Fyre\Utility\Path;
use InvalidArgumentException;
use Override;
use Psr\Http\Message\StreamInterface;
use Throwable;

use function bin2hex;
use function chmod;
use function class_exists;
use function clearstatcache;
use function dirname;
use function explode;
use function fclose;
use function fflush;
use function file_exists;
use function filemtime;
use function filesize;
use function fopen;
use function fwrite;
use function is_dir;
use function is_file;
use function is_link;
use function link;
use function mkdir;
use function random_bytes;
use function realpath;
use function rename;
use function rtrim;
use function sprintf;
use function stat;
use function substr;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const FILEINFO_MIME_TYPE;

/**
 * Stores files beneath an application-controlled directory.
 */
class LocalStorage extends Storage
{
    #[SensitiveProperty]
    protected string $path;

    /**
     * Constructs a LocalStorage handler.
     *
     * @param array<string, mixed> $options The handler options.
     *
     * @throws InvalidArgumentException If the path is invalid.
     * @throws StorageException If the directory cannot be created or resolved.
     */
    public function __construct(array $options = [])
    {
        parent::__construct($options);

        $path = $this->config['path'] ?? null;

        if (!Path::isValidLocalPath($path)) {
            throw new InvalidArgumentException('Invalid local storage path.');
        }

        static::createDirectory($path);
        $path = realpath($path);

        if ($path === false) {
            throw new StorageException('Failed to resolve the storage directory.');
        }

        $this->path = $path;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function delete(string $key): void
    {
        $path = $this->resolvePath($key);

        if (file_exists($path) && !@unlink($path)) {
            throw new StorageException(sprintf(
                'Failed to delete file `%s`.',
                $key
            ));
        }
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function exists(string $key): bool
    {
        return $this->resolvePath($key) |> is_file(...);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function mimeType(string $key): string
    {
        $path = $this->filePath($key);

        if (!class_exists(finfo::class)) {
            throw new StorageException('The fileinfo extension is required to detect MIME types.');
        }

        $type = @new finfo(FILEINFO_MIME_TYPE)->file($path);

        if ($type === false) {
            throw new StorageException(sprintf(
                'Failed to determine the MIME type of file `%s`.',
                $key
            ));
        }

        return $type;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function modifiedTime(string $key): int
    {
        $path = $this->filePath($key);
        $time = @filemtime($path);

        if ($time === false) {
            throw new StorageException(sprintf(
                'Failed to determine the modification time of file `%s`.',
                $key
            ));
        }

        return $time;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function move(string $source, string $destination, bool $overwrite = true): void
    {
        if ($source === $destination) {
            throw new InvalidArgumentException('Source and destination keys must be different.');
        }

        $from = $this->filePath($source);
        $to = $this->resolvePath($destination);
        $directory = dirname($to);

        static::createDirectory($directory);

        if (!$overwrite && file_exists($to)) {
            throw new StorageException(sprintf(
                'Failed to publish file `%s`.',
                $destination
            ));
        }

        $file = @stat($from);
        $folder = @stat($directory);

        // A rename between hard links to the same inode succeeds without moving the file.
        if (
            $overwrite &&
            $file !== false &&
            $folder !== false &&
            $file['dev'] === $folder['dev'] &&
            $file['nlink'] === 1
        ) {
            if (!@rename($from, $to)) {
                throw new StorageException(sprintf(
                    'Failed to move file `%s` to `%s`.',
                    $source,
                    $destination
                ));
            }

            return;
        }

        $this->moveByCopy($source, $destination, $overwrite);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function readStream(string $key): StreamInterface
    {
        $path = $this->filePath($key);
        $resource = @fopen($path, 'rb');

        if ($resource === false) {
            throw new StorageException(sprintf(
                'Failed to open file `%s`.',
                $key
            ));
        }

        return new Stream($resource);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function size(string $key): int
    {
        $path = $this->filePath($key);
        $size = @filesize($path);

        if ($size === false) {
            throw new StorageException(sprintf(
                'Failed to determine the size of file `%s`.',
                $key
            ));
        }

        return $size;
    }

    /**
     * {@inheritDoc}
     *
     * Stages the write in the destination directory before publishing it.
     */
    #[Override]
    public function writeStream(string $key, StreamInterface $stream, bool $overwrite = true): void
    {
        $directory = $this->resolvePath($key) |> dirname(...);

        static::createDirectory($directory);

        $suffix = random_bytes(16) |> bin2hex(...);
        $temporaryPath = $directory.'/.'.$suffix.'.tmp';
        $target = @fopen($temporaryPath, 'xb');

        if ($target === false) {
            throw new StorageException('Failed to create a temporary storage file.');
        }

        try {
            try {
                if (!@chmod($temporaryPath, 0600)) {
                    throw new StorageException('Failed to secure storage file permissions.');
                }

                static::copyStream($stream, $target);
            } finally {
                fclose($target);
            }

            $path = $this->resolvePath($key);
            $published = $overwrite ?
                @rename($temporaryPath, $path) :
                @link($temporaryPath, $path);

            if (!$published) {
                throw new StorageException(sprintf(
                    'Failed to publish file `%s`.',
                    $key
                ));
            }
        } finally {
            @unlink($temporaryPath);
        }
    }

    /**
     * Returns the path of an existing file.
     *
     * @param string $key The file key.
     * @return string The absolute path.
     *
     * @throws StorageException If the file does not exist.
     */
    protected function filePath(string $key): string
    {
        $path = $this->resolvePath($key);

        if (!is_file($path)) {
            throw new StorageException(sprintf(
                'File `%s` does not exist.',
                $key
            ));
        }

        return $path;
    }

    /**
     * Claims the source before copying so cleanup never unlinks a replacement.
     *
     * @param string $source The source key.
     * @param string $destination The destination key.
     * @param bool $overwrite Whether to replace an existing file.
     *
     * @throws StorageException If the file cannot be moved or restored.
     */
    protected function moveByCopy(string $source, string $destination, bool $overwrite): void
    {
        $directory = dirname($source);
        $suffix = random_bytes(16) |> bin2hex(...);
        $temporaryKey = '.'.$suffix.'.tmp';

        if ($directory !== '.') {
            $temporaryKey = $directory.'/'.$temporaryKey;
        }

        $from = $this->filePath($source);
        $temporaryPath = $this->resolvePath($temporaryKey);

        if (!@rename($from, $temporaryPath)) {
            throw new StorageException(sprintf(
                'Failed to move file `%s` to `%s`.',
                $source,
                $destination
            ));
        }

        try {
            $this->copy($temporaryKey, $destination, $overwrite);
        } catch (Throwable $exception) {
            // Restore only if no other writer has taken the source key.
            if (!@link($temporaryPath, $from)) {
                throw new StorageException(sprintf(
                    'Failed to restore file `%s`. The original is available at `%s`.',
                    $source,
                    $temporaryKey
                ), 0, $exception);
            }

            $this->delete($temporaryKey);

            throw $exception;
        }

        $this->delete($temporaryKey);
    }

    /**
     * Resolves a relative key without following symbolic links.
     *
     * @param string $key The file key.
     * @return string The absolute path.
     *
     * @throws InvalidArgumentException If the key is invalid.
     * @throws StorageException If the path contains a symbolic link or the root has changed.
     */
    protected function resolvePath(string $key): string
    {
        static::validateKey($key);

        clearstatcache(true, $this->path);

        if (realpath($this->path) !== $this->path) {
            throw new StorageException('The storage directory is no longer available.');
        }

        $path = rtrim($this->path, DIRECTORY_SEPARATOR);
        $segments = explode('/', $key);

        foreach ($segments as $segment) {
            $path .= DIRECTORY_SEPARATOR.$segment;

            if (is_link($path)) {
                throw new StorageException('Storage keys cannot contain symbolic links.');
            }
        }

        return $path;
    }

    /**
     * Copies a stream without assuming that a read or write fills the buffer.
     *
     * @param StreamInterface $stream The source stream.
     * @param resource $target The destination file handle.
     *
     * @throws StorageException If the transfer fails.
     */
    protected static function copyStream(StreamInterface $stream, mixed $target): void
    {
        try {
            do {
                $data = $stream->read(8192);

                if ($data === '') {
                    if ($stream->eof()) {
                        break;
                    }

                    throw new StorageException('Failed to read the source stream.');
                }

                while ($data !== '') {
                    $written = @fwrite($target, $data);

                    if ($written === false || $written === 0) {
                        throw new StorageException('Failed to write the storage file.');
                    }

                    $data = substr($data, $written);
                }
            } while (!$stream->eof());
        } catch (StorageException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new StorageException('Failed to read the source stream.', 0, $exception);
        }

        if (!@fflush($target)) {
            throw new StorageException('Failed to flush the storage file.');
        }
    }

    /**
     * Creates the directory and any missing parents.
     *
     * @param string $path The directory path.
     *
     * @throws StorageException If the directory cannot be created.
     */
    protected static function createDirectory(string $path): void
    {
        if (
            !is_dir($path) &&
            !@mkdir($path, 0700, true) &&
            !is_dir($path)
        ) {
            throw new StorageException('Failed to create the storage directory.');
        }
    }
}
