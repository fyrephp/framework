<?php
declare(strict_types=1);

namespace Tests\TestCase\Storage;

use Fyre\Core\Container;
use Fyre\Http\Stream\IterableStream;
use Fyre\Storage\Exceptions\StorageException;
use Fyre\Storage\Handlers\LocalStorage;
use Fyre\Storage\Storage;
use Fyre\Storage\StorageManager;
use Fyre\Utility\FileSystem\Folder;
use Generator;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

use function bin2hex;
use function random_bytes;
use function scandir;
use function symlink;
use function sys_get_temp_dir;
use function unlink;

final class LocalStorageTest extends TestCase
{
    use StorageTestTrait;

    protected const EXCLUSIVE_WRITE_MESSAGE = 'Failed to publish file `file`.';

    protected const MISSING_FILE_MESSAGE = 'File `missing` does not exist.';

    protected const STREAM_READ_MESSAGE = 'Failed to read the source stream.';

    protected string $path;

    protected Storage $storage;

    public function testDirectorySymlink(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageIs('Storage keys cannot contain symbolic links.');

        $link = $this->path.'/link';

        if (!@symlink($this->path, $link)) {
            $this->markTestSkipped('Symbolic links are unavailable.');
        }

        try {
            $this->storage->write('link/file', 'contents');
        } finally {
            unlink($link);
        }
    }

    public function testExclusiveWriteWithConcurrentCreation(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageIs(self::EXCLUSIVE_WRITE_MESSAGE);

        $stream = new IterableStream(function(): Generator {
            $this->storage->write('file', 'concurrent');

            yield 'contents';
        });

        try {
            $this->storage->writeStream('file', $stream, overwrite: false);
        } finally {
            $this->assertSame(
                'concurrent',
                $this->storage->read('file')
            );
        }
    }

    public function testFailedWriteCleansUp(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageIs(self::STREAM_READ_MESSAGE);

        $stream = $this->createStub(StreamInterface::class);
        $stream->method('read')
            ->willReturn('');
        $stream->method('eof')
            ->willReturn(false);

        try {
            $this->storage->writeStream('file', $stream);
        } finally {
            $this->assertSame(
                ['.', '..'],
                scandir($this->path)
            );
        }
    }

    public function testFileSymlink(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageIs('Storage keys cannot contain symbolic links.');

        $this->storage->write('file', 'contents');
        $link = $this->path.'/link';

        if (!@symlink($this->path.'/file', $link)) {
            $this->markTestSkipped('Symbolic links are unavailable.');
        }

        try {
            $this->storage->read('link');
        } finally {
            unlink($link);
        }
    }

    public function testInvalidPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('A local storage path is required.');

        new LocalStorage(['path' => 'php://temp']);
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testMimeType(): void
    {
        $this->storage->write('image.png', 'This is a test.');

        $this->assertSame(
            'text/plain',
            $this->storage->mimeType('image.png')
        );
    }

    public function testMoveWithDifferentCase(): void
    {
        $this->storage->write('file', 'contents');

        $this->storage->move('file', 'File');

        $this->assertSame(
            'contents',
            $this->storage->read('File')
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $suffix = random_bytes(8) |> bin2hex(...);
        $this->path = sys_get_temp_dir().'/fyre-storage-'.$suffix;

        $this->storage = new Container()
            ->use(StorageManager::class)
            ->build([
                'className' => LocalStorage::class,
                'path' => $this->path,
            ]);
    }

    #[Override]
    protected function tearDown(): void
    {
        new Folder($this->path)->delete();
    }
}
