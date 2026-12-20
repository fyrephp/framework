<?php
declare(strict_types=1);

namespace Fyre\Http;

use Closure;
use finfo;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Storage\Storage;
use InvalidArgumentException;
use OverflowException;
use Override;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Throwable;

use function bin2hex;
use function chmod;
use function class_exists;
use function is_dir;
use function is_string;
use function is_uploaded_file;
use function link;
use function move_uploaded_file;
use function preg_match;
use function random_bytes;
use function realpath;
use function rename;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;

use const FILEINFO_MIME_TYPE;
use const UPLOAD_ERR_OK;

/**
 * Provides a PSR-7 {@see UploadedFileInterface} implementation wrapping a PHP upload
 * temporary file.
 */
class UploadedFile implements UploadedFileInterface
{
    use DebugTrait;

    protected string|null $file = null;

    protected bool $hasMoved = false;

    protected int|null $size;

    protected StreamInterface|null $stream = null;

    /**
     * Constructs an UploadedFile.
     *
     * @param StreamInterface|string $source The uploaded file path or stream.
     * @param int|null $size The uploaded file size.
     * @param int $error The uploaded error code.
     * @param string|null $clientFilename The client filename.
     * @param string|null $clientMediaType The client media type.
     */
    public function __construct(
        StreamInterface|string $source,
        int|null $size = null,
        protected int $error = UPLOAD_ERR_OK,
        protected string|null $clientFilename = null,
        protected string|null $clientMediaType = null
    ) {
        if ($source instanceof StreamInterface) {
            $this->stream = $source;
            $this->size = $size ?? $source->getSize();
        } else {
            $this->file = $source;
            $this->size = $size;
        }
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getClientFilename(): string|null
    {
        return $this->clientFilename;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getClientMediaType(): string|null
    {
        return $this->clientMediaType;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getError(): int
    {
        return $this->error;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getSize(): int|null
    {
        return $this->size;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getStream(): StreamInterface
    {
        if ($this->hasMoved) {
            throw new RuntimeException(sprintf(
                'Upload already moved: %s',
                $this->clientFilename ?? ''
            ));
        }

        if ($this->stream) {
            return $this->stream;
        }

        if ($this->file === null) {
            throw new RuntimeException('Upload stream is not available.');
        }

        return $this->stream = Stream::createFromFile($this->file);
    }

    /**
     * {@inheritDoc}
     *
     * This method can only be called once.
     *
     * @throws RuntimeException If the upload is invalid, or cannot be moved.
     */
    #[Override]
    public function moveTo(string $targetPath): void
    {
        $this->checkUpload();

        if ($this->file === null) {
            $this->moveStream($targetPath);
            $this->hasMoved = true;

            return;
        }

        $this->stream?->close();
        $this->stream = null;

        $moved = is_uploaded_file($this->file) ?
            move_uploaded_file($this->file, $targetPath) :
            @rename($this->file, $targetPath);

        if (!$moved) {
            throw new RuntimeException(sprintf(
                'Failed to move upload `%s` to `%s`.',
                $this->clientFilename ?? '',
                $targetPath
            ));
        }

        $this->hasMoved = true;
    }

    /**
     * Stores an upload in an existing, application-controlled directory outside the web root.
     *
     * @param string $directory The destination directory.
     * @param array<string, string> $allowedTypes The allowed MIME types and file extensions.
     * @param int $maxSize The maximum size in bytes.
     * @return string The generated filename, without the directory.
     *
     * @throws InvalidArgumentException If the storage options are invalid.
     * @throws RuntimeException If the upload is invalid or cannot be stored.
     */
    public function store(string $directory, array $allowedTypes, int $maxSize): string
    {
        $this->checkUpload();

        static::validateStoreOptions($allowedTypes, $maxSize);

        $path = realpath($directory);

        if ($directory === '' || $path === false || !is_dir($path)) {
            throw new InvalidArgumentException('Upload directory must exist.');
        }

        [$temporaryPath, $name] = $this->prepareUpload($path, $allowedTypes, $maxSize);
        $destination = $path.'/'.$name;

        try {
            if (!@link($temporaryPath, $destination)) {
                throw new RuntimeException('Failed to store upload.');
            }
        } finally {
            @unlink($temporaryPath);
        }

        $this->completeUpload($destination, static function(string $path): void {
            @unlink($path);
        });

        return $name;
    }

    /**
     * Stores an upload using a storage handler without replacing an existing file.
     *
     * @param Storage $storage The destination handler.
     * @param string $directory The relative directory, or an empty string for the root.
     * @param array<string, string> $allowedTypes The allowed MIME types and file extensions.
     * @param int $maxSize The maximum size in bytes.
     * @return string The generated key, including the directory.
     *
     * @throws InvalidArgumentException If the storage options are invalid.
     * @throws RuntimeException If the upload is invalid or cannot be stored.
     */
    public function storeTo(Storage $storage, string $directory, array $allowedTypes, int $maxSize): string
    {
        $this->checkUpload();

        if ($directory !== '') {
            Storage::validateKey($directory);
        }

        static::validateStoreOptions($allowedTypes, $maxSize);

        [$temporaryPath, $name] = $this->prepareUpload(sys_get_temp_dir(), $allowedTypes, $maxSize);
        $key = $directory === '' ? $name : $directory.'/'.$name;
        $stream = null;

        try {
            $stream = Stream::createFromFile($temporaryPath, 'rb');
            $storage->writeStream($key, $stream, overwrite: false);
        } finally {
            $stream?->close();
            @unlink($temporaryPath);
        }

        $this->completeUpload($key, $storage->delete(...));

        return $key;
    }

    /**
     * Checks whether the upload can be moved.
     *
     * @throws RuntimeException If the upload has already moved or has an upload error.
     */
    protected function checkUpload(): void
    {
        if ($this->hasMoved) {
            throw new RuntimeException(sprintf(
                'Upload already moved: %s',
                $this->clientFilename ?? ''
            ));
        }

        if ($this->error !== UPLOAD_ERR_OK) {
            throw new RuntimeException(sprintf(
                'Upload is not valid: %s',
                $this->clientFilename ?? ''
            ));
        }
    }

    /**
     * Consumes the upload or removes the published file if cleanup fails.
     *
     * @param string $destination The published path or storage key.
     * @param Closure(string): void $delete The destination cleanup callback.
     *
     * @throws RuntimeException If the upload source cannot be removed.
     */
    protected function completeUpload(string $destination, Closure $delete): void
    {
        try {
            $this->stream?->close();
            $this->stream = null;

            if ($this->file !== null && !@unlink($this->file)) {
                throw new RuntimeException('Failed to remove upload source.');
            }
        } catch (Throwable $exception) {
            $delete($destination);

            throw $exception;
        }

        $this->hasMoved = true;
    }

    /**
     * Copies the upload into a new temporary file.
     *
     * @param string $path The temporary path.
     * @param int|null $maxSize The maximum upload size in bytes.
     *
     * @throws RuntimeException If the upload is too large or the copy fails.
     */
    protected function copyToFile(string $path, int|null $maxSize = null): void
    {
        $source = $this->getStream();

        if ($source->isSeekable()) {
            $source->rewind();
        }

        $target = @Stream::createFromFile($path, 'xb');

        try {
            try {
                if ($maxSize !== null && !@chmod($path, 0600)) {
                    throw new RuntimeException('Failed to secure upload permissions.');
                }

                Stream::copy($source, $target, $maxSize);
            } catch (OverflowException $exception) {
                throw new RuntimeException('Upload exceeds the size limit.', 0, $exception);
            } finally {
                $target->close();
            }
        } catch (Throwable $exception) {
            @unlink($path);

            throw $exception;
        }
    }

    /**
     * Moves a stream-backed upload.
     *
     * @param string $targetPath The target path.
     */
    protected function moveStream(string $targetPath): void
    {
        try {
            $suffix = random_bytes(8) |> bin2hex(...);
            $temporaryPath = $targetPath.'.'.$suffix.'.tmp';

            $this->copyToFile($temporaryPath);

            if (!@rename($temporaryPath, $targetPath)) {
                @unlink($temporaryPath);

                throw new RuntimeException();
            }

            $this->stream?->close();
            $this->stream = null;
        } catch (Throwable $exception) {
            throw new RuntimeException(sprintf(
                'Failed to move upload `%s` to `%s`.',
                $this->clientFilename ?? '',
                $targetPath
            ), 0, $exception);
        }
    }

    /**
     * Stages the upload and generates a filename from its detected MIME type.
     *
     * @param string $directory The temporary directory.
     * @param array<string, string> $allowedTypes The allowed MIME types and file extensions.
     * @param int $maxSize The maximum size in bytes.
     * @return array{string, string} The temporary path and generated filename.
     *
     * @throws RuntimeException If the upload cannot be staged or its contents are invalid.
     */
    protected function prepareUpload(string $directory, array $allowedTypes, int $maxSize): array
    {
        $suffix = random_bytes(16) |> bin2hex(...);
        $temporaryPath = $directory.'/.'.$suffix.'.tmp';

        $this->copyToFile($temporaryPath, $maxSize);

        try {
            if (!class_exists(finfo::class)) {
                throw new RuntimeException('The fileinfo extension is required to detect MIME types.');
            }

            $type = new finfo(FILEINFO_MIME_TYPE)->file($temporaryPath);

            if ($type === false || !isset($allowedTypes[$type])) {
                throw new RuntimeException('Upload type is not allowed.');
            }

            $id = random_bytes(16) |> bin2hex(...);

            return [$temporaryPath, $id.'.'.$allowedTypes[$type]];
        } catch (Throwable $exception) {
            @unlink($temporaryPath);

            throw $exception;
        }
    }

    /**
     * Validates the upload size limit and allowed file extensions.
     *
     * @param array<string, string> $allowedTypes The allowed MIME types and file extensions.
     * @param int $maxSize The maximum size in bytes.
     *
     * @throws InvalidArgumentException If the storage options are invalid.
     */
    protected static function validateStoreOptions(array $allowedTypes, int $maxSize): void
    {
        if ($maxSize < 1) {
            throw new InvalidArgumentException('Maximum upload size must be greater than 0.');
        }

        if ($allowedTypes === []) {
            throw new InvalidArgumentException('Allowed upload types must not be empty.');
        }

        foreach ($allowedTypes as $extension) {
            if (!is_string($extension) || !preg_match('/\A[a-zA-Z0-9]+\z/', $extension)) {
                throw new InvalidArgumentException('Upload extensions must be alphanumeric.');
            }
        }
    }
}
