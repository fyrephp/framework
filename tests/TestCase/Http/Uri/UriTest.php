<?php
declare(strict_types=1);

namespace Tests\TestCase\Http\Uri;

use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Http\Uri;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function class_uses;

final class UriTest extends TestCase
{
    use UriAttributesGetTestTrait;
    use UriAttributesWithTestTrait;
    use UriQueryTestTrait;
    use UriRelativeTestTrait;

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function hostProvider(): array
    {
        return [
            'domain' => ['EXAMPLE.COM.', 'example.com'],
            'empty' => ['', null],
            'international domain' => ['bücher.example', 'xn--bcher-kva.example'],
            'IPv4' => ['127.0.0.1', '127.0.0.1'],
            'IPv6' => ['[2001:DB8::1]', '[2001:db8::1]'],
            'leading dot' => ['.example.com', null],
            'multiple trailing dots' => ['example.com..', null],
            'port' => ['example.com:443', null],
            'wildcard' => ['*.example.com', null],
        ];
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidPortProvider(): array
    {
        return [
            'negative' => [-1],
            'too large' => [65536],
            'zero' => [0],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function uriProvider(): array
    {
        return [
            'basic' => ['https://domain.com/', 'https://domain.com/'],
            'fragment' => ['https://domain.com/#test', 'https://domain.com/#test'],
            'maximum port' => ['https://domain.com:65535/', 'https://domain.com:65535/'],
            'minimum port' => ['https://domain.com:1/', 'https://domain.com:1/'],
            'password' => ['https://user:password@domain.com/', 'https://user:password@domain.com/'],
            'path' => ['https://domain.com/path/deep', 'https://domain.com/path/deep'],
            'port' => ['https://domain.com:3000/', 'https://domain.com:3000/'],
            'query' => ['https://domain.com/?test=1', 'https://domain.com/?test=1'],
            'username' => ['https://user@domain.com/', 'https://user@domain.com/'],
            'without host' => ['/path/deep', '/path/deep'],
            'with trailing slash' => ['/path/deep/', '/path/deep/'],
        ];
    }

    public function testConstructorInvalidPort(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('URI port must be between 1 and 65535.');

        new Uri('https://example.com:0/');
    }

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(Uri::class)
        );
    }

    public function testGetDefaultPort(): void
    {
        $this->assertSame(80, Uri::getDefaultPort('http'));
        $this->assertSame(443, Uri::getDefaultPort('HTTPS'));
        $this->assertNull(Uri::getDefaultPort('fyre-unknown'));
    }

    public function testMacro(): void
    {
        $this->assertContains(
            MacroTrait::class,
            class_uses(Uri::class)
        );
    }

    #[DataProvider('hostProvider')]
    public function testNormalizeHost(string $host, string|null $expected): void
    {
        $this->assertSame(
            $expected,
            Uri::normalizeHost($host)
        );
    }

    #[DataProvider('uriProvider')]
    public function testUri(string $value, string $expected): void
    {
        $this->assertSame(
            $expected,
            Uri::createFromString($value)->getUri()
        );
    }
}
