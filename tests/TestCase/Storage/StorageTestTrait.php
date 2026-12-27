<?php
declare(strict_types=1);

namespace Tests\TestCase\Storage;

use Fyre\Http\Stream;
use Fyre\Http\Stream\IterableStream;
use Fyre\Storage\Exceptions\StorageException;
use Fyre\Storage\Storage;
use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function str_repeat;

/**
 * @property Storage $storage
 */
trait StorageTestTrait
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidKeyProvider(): array
    {
        return [
            'absolute' => ['/file', 'Invalid storage key path segment.'],
            'backslash' => ['dir\\file', 'Storage keys must be relative file paths.'],
            'current directory' => ['dir/./file', 'Invalid storage key path segment.'],
            'drive' => ['C:/file', 'Storage keys must be relative file paths.'],
            'empty' => ['', 'Invalid storage key path segment.'],
            'empty segment' => ['dir//file', 'Invalid storage key path segment.'],
            'null byte' => ["dir/\0file", 'Storage keys must be relative file paths.'],
            'parent' => ['../file', 'Invalid storage key path segment.'],
            'stream wrapper' => ['php://temp', 'Storage keys must be relative file paths.'],
            'trailing slash' => ['dir/', 'Invalid storage key path segment.'],
            'traversal' => ['dir/../../file', 'Invalid storage key path segment.'],
            'whitespace' => ['.. /file', 'Invalid storage key path segment.'],
        ];
    }

    public function testCopy(): void
    {
        $this->storage->write('source', 'contents');

        $this->storage->copy('source', 'nested/copy');

        $this->assertSame(
            'contents',
            $this->storage->read('nested/copy')
        );

        $this->assertTrue(
            $this->storage->exists('source')
        );
    }

    public function testDelete(): void
    {
        $this->storage->write('file', 'contents');

        $this->storage->delete('file');

        $this->assertFalse(
            $this->storage->exists('file')
        );
    }

    public function testDeleteMissingFile(): void
    {
        $this->storage->delete('file');

        $this->assertFalse(
            $this->storage->exists('file')
        );
    }

    public function testExclusiveMove(): void
    {
        $this->storage->write('nested/source', 'contents');

        $this->storage->move('nested/source', 'archive/file', overwrite: false);

        $this->assertFalse(
            $this->storage->exists('nested/source')
        );

        $this->assertSame(
            'contents',
            $this->storage->read('archive/file')
        );
    }

    public function testExclusiveMovePreservesBothFiles(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageIs(static::EXCLUSIVE_WRITE_MESSAGE);

        $this->storage->write('source', 'first');
        $this->storage->write('file', 'second');

        try {
            $this->storage->move('source', 'file', overwrite: false);
        } finally {

            $this->assertSame(
                'first',
                $this->storage->read('source')
            );

            $this->assertSame(
                'second',
                $this->storage->read('file')
            );
        }
    }

    public function testExclusiveWrite(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageIs(static::EXCLUSIVE_WRITE_MESSAGE);

        $this->storage->write('file', 'first', overwrite: false);

        try {
            $this->storage->write('file', 'second', overwrite: false);
        } finally {

            $this->assertSame(
                'first',
                $this->storage->read('file')
            );
        }
    }

    public function testExists(): void
    {
        $this->storage->write('file', 'contents');

        $this->assertTrue(
            $this->storage->exists('file')
        );
    }

    public function testExistsMissingFile(): void
    {
        $this->assertFalse(
            $this->storage->exists('missing')
        );
    }

    public function testFailedWritePreservesContents(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageIs(static::STREAM_READ_MESSAGE);

        $this->storage->write('file', 'original');

        $stream = new IterableStream(static function(): Generator {
            yield str_repeat('a', 8192);

            throw new RuntimeException('Read failed.');
        });

        try {
            $this->storage->writeStream('file', $stream);
        } finally {

            $this->assertSame(
                'original',
                $this->storage->read('file')
            );
        }
    }

    #[DataProvider('invalidKeyProvider')]
    public function testInvalidKey(string $key, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);

        $this->storage->write($key, 'contents');
    }

    public function testModifiedTime(): void
    {
        $this->storage->write('file', 'contents');

        $this->assertGreaterThan(
            0,
            $this->storage->modifiedTime('file')
        );
    }

    public function testMove(): void
    {
        $this->storage->write('source', 'contents');

        $this->storage->move('source', 'nested/destination');

        $this->assertFalse(
            $this->storage->exists('source')
        );

        $this->assertSame(
            'contents',
            $this->storage->read('nested/destination')
        );
    }

    public function testMoveSameKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Source and destination keys must be different.');

        $this->storage->write('file', 'contents');

        try {
            $this->storage->move('file', 'file');
        } finally {

            $this->assertTrue(
                $this->storage->exists('file')
            );
        }
    }

    public function testNonSeekableStream(): void
    {
        $stream = new IterableStream(['first', 'second']);

        $this->storage->writeStream('file', $stream);

        $this->assertSame(
            'firstsecond',
            $this->storage->read('file')
        );
    }

    public function testReadMissingFile(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageIs(static::MISSING_FILE_MESSAGE);

        $this->storage->read('missing');
    }

    public function testReadWrite(): void
    {
        $this->storage->write('nested/file', 'contents');

        $this->assertSame(
            'contents',
            $this->storage->read('nested/file')
        );
    }

    public function testReadWriteStream(): void
    {
        $contents = str_repeat("a\0b", 8192);
        $source = Stream::createFromString('prefix'.$contents);
        $source->seek(6);

        try {
            $this->storage->writeStream('file', $source);

            $this->assertTrue(
                $source->isReadable()
            );
        } finally {
            $source->close();
        }

        $stream = $this->storage->readStream('file');

        try {

            $this->assertSame(
                $contents,
                $stream->getContents()
            );
        } finally {
            $stream->close();
        }
    }

    public function testSize(): void
    {
        $this->storage->write('nested/file', '');

        $this->assertSame(
            0,
            $this->storage->size('nested/file')
        );

        $this->storage->write('nested/file', 'contents');

        $this->assertSame(
            8,
            $this->storage->size('nested/file')
        );
    }

    public function testSizeMissingFile(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageIs(static::MISSING_FILE_MESSAGE);

        $this->storage->size('missing');
    }
}
