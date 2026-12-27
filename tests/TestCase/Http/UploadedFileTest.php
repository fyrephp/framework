<?php
declare(strict_types=1);

namespace Tests\TestCase\Http;

use Closure;
use Fyre\Core\Container;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Http\Stream;
use Fyre\Http\UploadedFile;
use Fyre\Storage\Exceptions\StorageException;
use Fyre\Storage\Handlers\LocalStorage;
use Fyre\Storage\Storage;
use Fyre\Storage\StorageManager;
use Fyre\Utility\FileSystem\Folder;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

use function bin2hex;
use function class_uses;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function str_repeat;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const UPLOAD_ERR_NO_FILE;
use const UPLOAD_ERR_OK;

final class UploadedFileTest extends TestCase
{
    /**
     * @return array<string, array{array<string, string>, int, string}>
     */
    public static function invalidStoreOptionsProvider(): array
    {
        return [
            'empty types' => [
                [],
                1024,
                'Allowed upload types must not be empty.',
            ],
            'invalid extension' => [
                ['text/plain' => '../txt'],
                1024,
                'Upload extensions must be alphanumeric.',
            ],
            'zero maximum size' => [
                ['text/plain' => 'txt'],
                0,
                'Maximum upload size must be greater than 0.',
            ],
        ];
    }

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(UploadedFile::class)
        );
    }

    public function testGetClientFilename(): void
    {
        $file = new UploadedFile(
            '/tmp/php1',
            1,
            UPLOAD_ERR_OK,
            'test.txt',
            'text/plain'
        );

        $this->assertSame(
            'test.txt',
            $file->getClientFilename()
        );
    }

    public function testGetClientMediaType(): void
    {
        $file = new UploadedFile(
            '/tmp/php1',
            1,
            UPLOAD_ERR_OK,
            'test.txt',
            'text/plain'
        );

        $this->assertSame(
            'text/plain',
            $file->getClientMediaType()
        );
    }

    public function testGetError(): void
    {
        $file = new UploadedFile(
            '/tmp/php1',
            1,
            UPLOAD_ERR_NO_FILE,
            'test.txt',
            'text/plain'
        );

        $this->assertSame(
            UPLOAD_ERR_NO_FILE,
            $file->getError()
        );
    }

    public function testGetSize(): void
    {
        $file = new UploadedFile(
            '/tmp/php1',
            1,
            UPLOAD_ERR_OK,
            'test.txt',
            'text/plain'
        );

        $this->assertSame(
            1,
            $file->getSize()
        );
    }

    public function testGetStream(): void
    {
        $filePath = tempnam('/tmp', 'uploaded-file');

        $this->assertIsString($filePath);

        file_put_contents($filePath, 'This is a test.');

        $file = new UploadedFile(
            $filePath,
            15,
            UPLOAD_ERR_OK,
            'test.txt',
            'text/plain'
        );

        $stream = $file->getStream();

        $this->assertSame(
            $stream,
            $file->getStream()
        );

        $this->assertSame(
            'This is a test.',
            $stream->getContents()
        );

        @unlink($filePath);
    }

    public function testGetStreamMoved(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload already moved: test.txt');

        $filePath = tempnam(sys_get_temp_dir(), 'uploaded-file');

        $this->assertIsString($filePath);

        $targetPath = $filePath.'.moved';
        file_put_contents($filePath, 'This is a test.');

        $file = new UploadedFile(
            $filePath,
            15,
            UPLOAD_ERR_OK,
            'test.txt',
            'text/plain'
        );

        try {
            $file->moveTo($targetPath);
            $file->getStream();
        } finally {
            @unlink($filePath);
            @unlink($targetPath);
        }
    }

    public function testMoveTo(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Failed to move upload `test.txt` to `tmp/php1`.');

        $file = new UploadedFile(
            '/tmp/php1',
            1,
            UPLOAD_ERR_OK,
            'test.txt',
            'text/plain'
        );

        $file->moveTo('tmp/php1');
    }

    public function testMoveToFile(): void
    {
        $filePath = tempnam(sys_get_temp_dir(), 'uploaded-file');

        $this->assertIsString($filePath);

        $targetPath = $filePath.'.moved';
        file_put_contents($filePath, 'This is a test.');

        $file = new UploadedFile(
            $filePath,
            15,
            UPLOAD_ERR_OK,
            'test.txt',
            'text/plain'
        );

        try {
            $file->getStream();
            $file->moveTo($targetPath);

            $this->assertFileDoesNotExist($filePath);
            $this->assertSame(
                'This is a test.',
                file_get_contents($targetPath)
            );
        } finally {
            @unlink($filePath);
            @unlink($targetPath);
        }
    }

    public function testMoveToMoved(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload already moved: test.txt');

        $file = new UploadedFile(
            '/tmp/php1',
            1,
            UPLOAD_ERR_OK,
            'test.txt',
            'text/plain'
        );

        Closure::bind(function(): void {
            /** @var UploadedFile $this */
            $this->hasMoved = true;
        }, $file, UploadedFile::class)();

        $file->moveTo('tmp/php1');
    }

    public function testMoveToNotValid(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload is not valid: test.txt');

        $file = new UploadedFile(
            '/tmp/php1',
            1,
            UPLOAD_ERR_NO_FILE,
            'test.txt',
            'text/plain'
        );

        $file->moveTo('tmp/php1');
    }

    public function testMoveToStream(): void
    {
        $targetPath = tempnam(sys_get_temp_dir(), 'uploaded-file');

        $this->assertIsString($targetPath);

        @unlink($targetPath);

        $file = new UploadedFile(
            Stream::createFromString('This is a test.'),
            null,
            UPLOAD_ERR_OK,
            'test.txt',
            'text/plain'
        );

        try {
            $file->moveTo($targetPath);

            $this->assertSame(
                'This is a test.',
                file_get_contents($targetPath)
            );
        } finally {
            @unlink($targetPath);
        }
    }

    public function testMoveToStreamFailurePreservesTarget(): void
    {
        $targetPath = tempnam(sys_get_temp_dir(), 'uploaded-file');

        $this->assertIsString($targetPath);

        file_put_contents($targetPath, 'Original contents.');

        $read = 0;
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('eof')
            ->willReturn(false);
        $stream->method('read')
            ->willReturnCallback(static function() use (&$read): string {
                if ($read++ === 0) {
                    return 'Partial contents.';
                }

                throw new RuntimeException();
            });

        $file = new UploadedFile(
            $stream,
            17,
            UPLOAD_ERR_OK,
            'test.txt',
            'text/plain'
        );

        try {
            $file->moveTo($targetPath);
            $this->fail('Expected moveTo to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Failed to move upload `test.txt` to `'.$targetPath.'`.',
                $exception->getMessage()
            );
            $this->assertSame(
                'Original contents.',
                file_get_contents($targetPath)
            );
        } finally {
            @unlink($targetPath);
        }
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testStoreFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'uploaded-file');

        $this->assertIsString($path);

        file_put_contents($path, 'This is a test.');

        $file = new UploadedFile(
            $path,
            clientFilename: 'client.jpg',
            clientMediaType: 'image/jpeg'
        );

        try {
            $name = $file->store(sys_get_temp_dir(), ['text/plain' => 'txt'], 15);

            $this->assertMatchesRegularExpression('/\A[a-f0-9]{32}\.txt\z/', $name);
            $this->assertFileDoesNotExist($path);
            $this->assertStringEqualsFile(
                sys_get_temp_dir().'/'.$name,
                'This is a test.'
            );
        } finally {
            @unlink($path);

            if (isset($name)) {
                @unlink(sys_get_temp_dir().'/'.$name);
            }
        }
    }

    public function testStoreInvalidDirectory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Upload directory must exist.');

        $file = new UploadedFile(Stream::createFromString('This is a test.'));

        $file->store('', ['text/plain' => 'txt'], 1024);
    }

    /**
     * @param array<string, string> $allowedTypes
     */
    #[DataProvider('invalidStoreOptionsProvider')]
    public function testStoreInvalidOptions(array $allowedTypes, int $maxSize, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);

        $file = new UploadedFile(Stream::createFromString('This is a test.'));

        $file->store(sys_get_temp_dir(), $allowedTypes, $maxSize);
    }

    public function testStoreInvalidUpload(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload is not valid: test.txt');

        $file = new UploadedFile(
            '',
            error: UPLOAD_ERR_NO_FILE,
            clientFilename: 'test.txt'
        );

        $file->store(sys_get_temp_dir(), ['text/plain' => 'txt'], 1024);
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testStoreRejectsClientMediaType(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload type is not allowed.');

        $file = new UploadedFile(
            Stream::createFromString('This is a test.'),
            clientMediaType: 'image/png'
        );

        $file->store(sys_get_temp_dir(), ['image/png' => 'png'], 1024);
    }

    public function testStoreSizeLimitCleansUp(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload exceeds the size limit.');

        $suffix = random_bytes(8) |> bin2hex(...);
        $directory = sys_get_temp_dir().'/fyre-upload-'.$suffix;

        mkdir($directory, 0700);

        $stream = Stream::createFromString(str_repeat('a', 8193));
        $file = new UploadedFile($stream, 1);

        try {
            $file->store($directory, ['text/plain' => 'txt'], 8192);
        } finally {
            $this->assertSame(
                ['.', '..'],
                scandir($directory)
            );

            rmdir($directory);
        }
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testStoreSourceCloseFailureCleansUp(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Failed to close source.');

        $stream = $this->createStub(StreamInterface::class);
        $stream->method('read')
            ->willReturn('This is a test.');
        $stream->method('eof')
            ->willReturn(true);
        $stream->method('close')
            ->willThrowException(new RuntimeException('Failed to close source.'));

        $file = new UploadedFile($stream, 15);
        $suffix = random_bytes(8) |> bin2hex(...);
        $directory = sys_get_temp_dir().'/fyre-upload-'.$suffix;

        mkdir($directory, 0700);

        try {
            $file->store($directory, ['text/plain' => 'txt'], 1024);
        } finally {
            $this->assertSame(
                ['.', '..'],
                scandir($directory)
            );

            rmdir($directory);
        }
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testStoreStream(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload already moved: test.txt');

        $stream = Stream::createFromString('This is a test.');
        $stream->read(5);

        $file = new UploadedFile($stream, clientFilename: 'test.txt');
        $name = $file->store(sys_get_temp_dir(), ['text/plain' => 'txt'], 1024);
        $path = sys_get_temp_dir().'/'.$name;

        try {
            $this->assertStringEqualsFile($path, 'This is a test.');

            $file->getStream();
        } finally {
            @unlink($path);
        }
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testStoreTo(): void
    {
        $suffix = random_bytes(8) |> bin2hex(...);
        $directory = sys_get_temp_dir().'/fyre-upload-'.$suffix;

        $storage = new Container()
            ->use(StorageManager::class)
            ->build([
                'className' => LocalStorage::class,
                'path' => $directory,
            ]);

        $source = $directory.'/source';
        file_put_contents($source, 'This is a test.');

        $file = new UploadedFile($source, clientFilename: '../client.png', clientMediaType: 'image/png');

        try {
            $key = $file->storeTo($storage, 'docs/text', ['text/plain' => 'txt'], 15);

            $this->assertMatchesRegularExpression(
                '#^docs/text/[a-f0-9]{32}\.txt$#',
                $key
            );

            $this->assertSame(
                'This is a test.',
                $storage->read($key)
            );

            $this->assertFileDoesNotExist($source);
        } finally {
            new Folder($directory)->delete();
        }
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testStoreToConsumesUpload(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload already moved: test.txt');

        $storage = $this->createStub(Storage::class);
        $stream = Stream::createFromString('This is a test.');
        $file = new UploadedFile($stream, clientFilename: 'test.txt');

        $file->storeTo($storage, 'docs', ['text/plain' => 'txt'], 1024);

        $file->getStream();
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testStoreToFailedWriteKeepsSource(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageIs('Write failed.');

        $storage = $this->createMock(Storage::class);
        $storage->expects($this->once())
            ->method('writeStream')
            ->with(
                $this->matchesRegularExpression('/^[a-f0-9]{32}\.txt$/'),
                $this->isInstanceOf(StreamInterface::class),
                false
            )
            ->willThrowException(new StorageException('Write failed.'));
        $storage->expects($this->never())
            ->method('delete');

        $stream = Stream::createFromString('This is a test.');
        $file = new UploadedFile($stream);

        try {
            $file->storeTo($storage, '', ['text/plain' => 'txt'], 1024);
        } finally {

            $this->assertSame(
                $stream,
                $file->getStream()
            );

            $this->assertTrue(
                $stream->isReadable()
            );
        }
    }

    public function testStoreToInvalidDirectory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid storage key path segment.');

        $storage = $this->createStub(Storage::class);
        $file = new UploadedFile(Stream::createFromString('This is a test.'));

        $file->storeTo($storage, '../docs', ['text/plain' => 'txt'], 1024);
    }

    /**
     * @param array<string, string> $allowedTypes
     */
    #[DataProvider('invalidStoreOptionsProvider')]
    public function testStoreToInvalidOptions(array $allowedTypes, int $maxSize, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);

        $storage = $this->createMock(Storage::class);
        $storage->expects($this->never())
            ->method('writeStream');

        $file = new UploadedFile(Stream::createFromString('This is a test.'));

        $file->storeTo($storage, 'docs', $allowedTypes, $maxSize);
    }

    public function testStoreToInvalidUpload(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload is not valid: test.txt');

        $storage = $this->createMock(Storage::class);
        $storage->expects($this->never())
            ->method('writeStream');

        $file = new UploadedFile(
            '',
            error: UPLOAD_ERR_NO_FILE,
            clientFilename: 'test.txt'
        );

        $file->storeTo($storage, 'docs', ['text/plain' => 'txt'], 1024);
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testStoreToRejectsClientMediaType(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload type is not allowed.');

        $storage = $this->createMock(Storage::class);
        $storage->expects($this->never())
            ->method('writeStream');

        $stream = Stream::createFromString('This is a test.');
        $file = new UploadedFile($stream, clientMediaType: 'image/png');

        $file->storeTo($storage, 'images', ['image/png' => 'png'], 1024);
    }

    public function testStoreToSizeLimit(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Upload exceeds the size limit.');

        $storage = $this->createMock(Storage::class);
        $storage->expects($this->never())
            ->method('writeStream');

        $stream = Stream::createFromString('This is a test.');
        $stream->read(5);
        $file = new UploadedFile($stream, 1);

        $file->storeTo($storage, 'docs', ['text/plain' => 'txt'], 10);
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testStoreToSourceCloseFailureCleansUp(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Failed to close source.');

        $suffix = random_bytes(8) |> bin2hex(...);
        $directory = sys_get_temp_dir().'/fyre-upload-'.$suffix;

        $storage = new Container()
            ->use(StorageManager::class)
            ->build([
                'className' => LocalStorage::class,
                'path' => $directory,
            ]);

        $stream = $this->createStub(StreamInterface::class);
        $stream->method('read')
            ->willReturn('This is a test.');
        $stream->method('eof')
            ->willReturn(true);
        $stream->method('close')
            ->willThrowException(new RuntimeException('Failed to close source.'));

        $file = new UploadedFile($stream);

        try {
            $file->storeTo($storage, '', ['text/plain' => 'txt'], 1024);
        } finally {

            $this->assertSame(
                ['.', '..'],
                scandir($directory)
            );

            new Folder($directory)->delete();
        }
    }
}
