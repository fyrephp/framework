<?php
declare(strict_types=1);

namespace Tests\TestCase\Http;

use Fyre\Core\Exceptions\ErrorException;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Core\Traits\StaticMacroTrait;
use Fyre\Http\Stream;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

use function array_diff;
use function class_uses;
use function file_put_contents;
use function mkdir;
use function rmdir;
use function substr;
use function unlink;

final class StreamTest extends TestCase
{
    public function testConstructorInvalid(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Invalid stream resource.');

        // @phpstan-ignore argument.type
        new Stream(123);
    }

    public function testCopyHandlesPartialWrites(): void
    {
        $source = Stream::createFromString('abcdef');
        $source->read(2);

        $output = Stream::createFromString();
        $target = $this->createStub(StreamInterface::class);
        $target->method('write')
            ->willReturnCallback(static fn(string $data): int => substr($data, 0, 2) |> $output->write(...));

        Stream::copy($source, $target);

        $this->assertSame(
            'cdef',
            (string) $output
        );

        $this->assertTrue(
            $source->isReadable()
        );
    }

    public function testCopyRejectsStalledWrite(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Failed to write the destination stream.');

        $source = Stream::createFromString('test');
        $target = $this->createStub(StreamInterface::class);
        $target->method('write')->willReturn(0);

        Stream::copy($source, $target);
    }

    public function testCreateFromFileInvalidMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Stream file mode is not valid.');

        Stream::createFromFile('php://temp', 'invalid');
    }

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(Stream::class)
        );
    }

    public function testEof(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $this->assertFalse(
            $stream->eof()
        );
    }

    public function testEofEnded(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $stream->read(16);

        $this->assertTrue(
            $stream->eof()
        );
    }

    public function testEofInvalid(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $stream->close();

        $this->assertTrue(
            $stream->eof()
        );
    }

    public function testGetContents(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $this->assertSame(
            'This is a test.',
            $stream->getContents()
        );
    }

    public function testGetContentsInvalid(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Invalid stream resource.');

        $stream = Stream::createFromString('This is a test.');

        $stream->close();
        $stream->getContents();
    }

    public function testGetMetadata(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $this->assertArraysAreIdentical(
            [
                'wrapper_type' => 'PHP',
                'stream_type' => 'TEMP',
                'mode' => 'w+b',
                'unread_bytes' => 0,
                'seekable' => true,
                'uri' => 'php://temp',
            ],
            $stream->getMetadata()
        );
    }

    public function testGetMetadataKey(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $this->assertSame(
            'php://temp',
            $stream->getMetadata('uri')
        );
    }

    public function testGetMetadataKeyInvalid(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $this->assertNull(
            $stream->getMetadata('invalid')
        );
    }

    public function testGetSize(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $this->assertSame(
            15,
            $stream->getSize()
        );
    }

    public function testGetSizeInvalid(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Invalid stream resource.');

        $stream = Stream::createFromString('This is a test.');

        $stream->close();
        $stream->getSize();
    }

    public function testIsReadable(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $this->assertTrue(
            $stream->isReadable()
        );
    }

    public function testIsReadableInvalid(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $stream->close();

        $this->assertFalse(
            $stream->isReadable()
        );
    }

    public function testIsReadableNotReadable(): void
    {
        $stream = Stream::createFromFile('tmp/test.txt', 'w');

        $stream->close();

        $this->assertFalse(
            $stream->isReadable()
        );
    }

    public function testIsSeekable(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $this->assertTrue(
            $stream->isSeekable()
        );
    }

    public function testIsSeekableInvalid(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $stream->close();

        $this->assertFalse(
            $stream->isSeekable()
        );
    }

    public function testIsWritable(): void
    {
        $stream = Stream::createFromFile('tmp/test.txt', 'w');

        $this->assertTrue(
            $stream->isWritable()
        );
    }

    public function testIsWritableInvalid(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $stream->close();

        $this->assertFalse(
            $stream->isWritable()
        );
    }

    public function testIsWritableNotWritable(): void
    {
        $stream = Stream::createFromFile('tmp/test.txt');

        $this->assertFalse(
            $stream->isWritable()
        );
    }

    public function testMacro(): void
    {
        $this->assertEmpty(
            array_diff([MacroTrait::class, StaticMacroTrait::class], class_uses(Stream::class))
        );
    }

    public function testRead(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $this->assertSame(
            'This is a test.',
            $stream->read(16)
        );
    }

    public function testReadInvalidLength(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Read length must be greater than 0.');

        Stream::createFromString('This is a test.')->read(0);
    }

    public function testReadNotInvalid(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Invalid stream resource.');

        $stream = Stream::createFromString('This is a test.');

        $stream->close();
        $stream->read(16);
    }

    public function testReadNotReadable(): void
    {
        $this->expectException(ErrorException::class);
        $this->expectExceptionMessageIs('fread(): Read of 8192 bytes failed with errno=9 Bad file descriptor');

        $stream = Stream::createFromFile('tmp/test.txt', 'w');

        $stream->read(16);
    }

    public function testRewind(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $stream->seek(5);
        $stream->rewind();

        $this->assertSame(
            0,
            $stream->tell()
        );
    }

    public function testRewindInvalid(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Invalid stream resource.');

        $stream = Stream::createFromString('This is a test.');

        $stream->close();
        $stream->rewind();
    }

    public function testSeek(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $stream->seek(5);

        $this->assertSame(
            5,
            $stream->tell()
        );
    }

    public function testSeekInvalid(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Invalid stream resource.');

        $stream = Stream::createFromString('This is a test.');

        $stream->close();
        $stream->seek(5);
    }

    public function testTell(): void
    {
        $stream = Stream::createFromString('This is a test.');

        $this->assertSame(
            0,
            $stream->tell()
        );
    }

    public function testTellInvalid(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Invalid stream resource.');

        $stream = Stream::createFromString('This is a test.');

        $stream->close();
        $stream->tell();
    }

    public function testWrite(): void
    {
        $stream = Stream::createFromFile('tmp/test.txt', 'w+');

        $this->assertSame(
            5,
            $stream->write('Test.')
        );

        $stream->rewind();

        $this->assertSame(
            'Test.',
            (string) $stream
        );
    }

    public function testWriteInvalid(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Invalid stream resource.');

        $stream = Stream::createFromFile('tmp/test.txt', 'w');

        $stream->close();
        $stream->write('Test.');
    }

    public function testWriteNotWritable(): void
    {
        $this->expectException(ErrorException::class);
        $this->expectExceptionMessageIs('fwrite(): Write of 5 bytes failed with errno=9 Bad file descriptor');

        $stream = Stream::createFromFile('tmp/test.txt');

        $stream->write('Test.');
    }

    #[Override]
    protected function setUp(): void
    {
        @mkdir('tmp');
        file_put_contents('tmp/test.txt', 'This is a test.');
    }

    #[Override]
    protected function tearDown(): void
    {
        @unlink('tmp/test.txt');
        @rmdir('tmp');
    }
}
