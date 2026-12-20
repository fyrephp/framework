<?php
declare(strict_types=1);

namespace Fyre\Http\Session\Handlers;

use DirectoryIterator;
use Fyre\Core\Attributes\SensitiveProperty;
use Fyre\Http\Session\SessionHandler;
use Fyre\Utility\Path;
use Override;

use function fclose;
use function filemtime;
use function flock;
use function fopen;
use function ftruncate;
use function fwrite;
use function is_dir;
use function is_resource;
use function mkdir;
use function rewind;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function substr;
use function time;
use function touch;
use function unlink;

use const LOCK_EX;
use const LOCK_SH;

/**
 * Stores each session as a file under the configured save path. Files are named using the
 * handler prefix + session id.
 */
class FileSessionHandler extends SessionHandler
{
    #[SensitiveProperty]
    protected string $path;

    #[SensitiveProperty]
    protected string|null $pendingSessionId = null;

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function create_sid(): string
    {
        return $this->pendingSessionId = parent::create_sid();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function destroy(string $sessionId): bool
    {
        if (!static::isValidSessionId($sessionId)) {
            return false;
        }

        $filePath = $this->prepareKey($sessionId) |> Path::join($this->path, ?);

        @unlink($filePath);

        return true;
    }

    /**
     * {@inheritDoc}
     *
     * Only expired regular files matching the configured prefix and a valid session ID are removed.
     */
    #[Override]
    public function gc(int $expires): false|int
    {
        $maxLife = time() - $expires;
        $prefix = $this->config['prefix'];
        $prefixLength = strlen($prefix);

        $iterator = new DirectoryIterator($this->path);

        $deleted = 0;
        foreach ($iterator as $item) {
            if (!$item->isFile() || $item->isLink()) {
                continue;
            }

            $filename = $item->getFilename();

            if (
                !str_starts_with($filename, $prefix) ||
                !static::isValidSessionId(substr($filename, $prefixLength)) ||
                $item->getMTime() >= $maxLife
            ) {
                continue;
            }

            $filePath = $item->getPathname();

            if (@unlink($filePath)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * {@inheritDoc}
     *
     * Ensures the session directory exists.
     */
    #[Override]
    public function open(string $path, string $name): bool
    {
        if (!Path::isValidLocalPath($path)) {
            return false;
        }

        if (
            !is_dir($path) &&
            !@mkdir($path, 0700, true) &&
            !is_dir($path)
        ) {
            return false;
        }

        $this->path = $path;

        return true;
    }

    /**
     * {@inheritDoc}
     *
     * Note: Missing files return an empty string. Errors are suppressed.
     */
    #[Override]
    public function read(string $sessionId): false|string
    {
        if (!static::isValidSessionId($sessionId)) {
            return false;
        }

        $filePath = $this->prepareKey($sessionId) |> Path::join($this->path, ?);

        // PHP may refresh an empty session before its first write().
        $isNew = $sessionId === $this->pendingSessionId;

        if ($isNew) {
            $this->pendingSessionId = null;
        }

        $handle = @fopen($filePath, $isNew ? 'c+b' : 'rb');

        if ($handle === false) {
            return $isNew ? false : '';
        }

        if (!@flock($handle, LOCK_SH)) {
            @fclose($handle);

            return false;
        }

        $data = @stream_get_contents($handle);

        @fclose($handle);

        return $data;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function updateTimestamp(string $sessionId, string $data): bool
    {
        if (!$this->validateId($sessionId)) {
            return false;
        }

        $filePath = $this->prepareKey($sessionId) |> Path::join($this->path, ?);

        return touch($filePath);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function validateId(string $sessionId): bool
    {
        if (!static::isValidSessionId($sessionId)) {
            return false;
        }

        $filePath = $this->prepareKey($sessionId) |> Path::join($this->path, ?);
        $modified = @filemtime($filePath);

        return $modified !== false && $modified >= time() - $this->config['expires'];
    }

    /**
     * {@inheritDoc}
     *
     * Writes are locked with `LOCK_EX` to prevent concurrent file writes.
     */
    #[Override]
    public function write(string $sessionId, string $data): bool
    {
        if (!static::isValidSessionId($sessionId)) {
            return false;
        }

        $filePath = $this->prepareKey($sessionId) |> Path::join($this->path, ?);

        $handle = @fopen($filePath, 'c+b');

        if (!is_resource($handle)) {
            return false;
        }

        if (
            !@flock($handle, LOCK_EX) ||
            !@rewind($handle) ||
            !@ftruncate($handle, 0)
        ) {
            @fclose($handle);

            return false;
        }

        $result = @fwrite($handle, $data) !== false;

        @fclose($handle);

        return $result;
    }
}
