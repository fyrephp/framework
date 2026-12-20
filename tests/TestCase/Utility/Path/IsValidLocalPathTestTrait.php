<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Path;

use Fyre\Utility\Path;
use PHPUnit\Framework\Attributes\DataProvider;

trait IsValidLocalPathTestTrait
{
    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function isValidLocalPathProvider(): array
    {
        return [
            'absolute' => ['/tmp/files', true],
            'current directory' => ['.', true],
            'empty' => ['', false],
            'file wrapper' => ['file:///tmp/files', false],
            'non-string' => [123, false],
            'null' => [null, false],
            'null byte' => ["files\0name", false],
            'relative' => ['tmp/files', true],
            'stream wrapper' => ['php://temp', false],
            'windows drive letter' => ['C:\path\to\file', true],
            'zero' => ['0', true],
        ];
    }

    #[DataProvider('isValidLocalPathProvider')]
    public function testIsValidLocalPath(mixed $path, bool $expected): void
    {
        $this->assertSame(
            $expected,
            Path::isValidLocalPath($path)
        );
    }
}
