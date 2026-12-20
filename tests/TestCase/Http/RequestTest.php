<?php
declare(strict_types=1);

namespace Tests\TestCase\Http;

use Fyre\Http\Message;
use Fyre\Http\Request;
use Fyre\Http\Stream;
use Fyre\Http\Uri;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UriInterface;

final class RequestTest extends TestCase
{
    protected Request $request;

    protected Uri $uri;

    /**
     * @return array<string, array{string}>
     */
    public static function invalidRequestTargetProvider(): array
    {
        return [
            'carriage return' => ["/path\r"],
            'control character' => ["/path\x1F"],
            'delete' => ["/path\x7F"],
            'empty' => [''],
            'line feed' => ["/path\n"],
            'null byte' => ["/path\0"],
            'space' => ['/path name'],
            'tab' => ["/path\tname"],
        ];
    }

    public function testConstructorBody(): void
    {
        $body = $this->request->getBody();

        $this->assertInstanceOf(Stream::class, $body);
        $this->assertSame('test', $body->getContents());
    }

    public function testConstructorHeaders(): void
    {
        $this->assertArraysAreIdentical(
            ['value'],
            $this->request->getHeader('test')
        );
    }

    public function testConstructorHostHeader(): void
    {
        $this->assertArraysAreIdentical(
            ['test.com'],
            $this->request->getHeader('host')
        );
    }

    public function testConstructorHostHeaderWithPort(): void
    {
        $request = new Request('https://[::1]:8443/');

        $this->assertSame(
            '[::1]:8443',
            $request->getHeaderLine('Host')
        );
    }

    public function testConstructorInvalidHost(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs("Header value `example.com\r` is not valid.");

        $uri = $this->createStub(UriInterface::class);
        $uri->method('getHost')
            ->willReturn("example.com\r");

        new Request($uri);
    }

    public function testConstructorMethod(): void
    {
        $this->assertSame('POST', $this->request->getMethod());
    }

    public function testConstructorProtocolVersion(): void
    {
        $this->assertSame('2.0', $this->request->getProtocolVersion());
    }

    public function testConstructorRequestTarget(): void
    {
        $this->assertSame(
            '/path?a=1&b=2',
            $this->request->getRequestTarget()
        );
    }

    public function testConstructorUri(): void
    {
        $this->assertSame($this->uri, $this->request->getUri());
    }

    public function testGetMethod(): void
    {
        $request = new Request();

        $this->assertSame(
            'GET',
            $request->getMethod()
        );
    }

    public function testGetRequestTargetInvalidPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid request target.');

        $uri = $this->createStub(UriInterface::class);
        $uri->method('getPath')
            ->willReturn("/path\0");

        $request = new Request($uri);
        $request->getRequestTarget();
    }

    public function testGetRequestTargetInvalidQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid request target.');

        $uri = $this->createStub(UriInterface::class);
        $uri->method('getQuery')
            ->willReturn("q=test\n");

        $request = new Request($uri);
        $request->getRequestTarget();
    }

    public function testGetRequestTargetWithoutPath(): void
    {
        $request = new Request('https://example.com?0');

        $this->assertSame(
            '/?0',
            $request->getRequestTarget()
        );
    }

    public function testGetUri(): void
    {
        $request = new Request();

        $this->assertInstanceOf(
            Uri::class,
            $request->getUri()
        );
    }

    public function testMessage(): void
    {
        $request = new Request();

        $this->assertInstanceOf(
            Message::class,
            $request
        );
    }

    public function testWithMethod(): void
    {
        $request1 = new Request();
        $request2 = $request1->withMethod('post');

        $this->assertNotSame(
            $request1,
            $request2
        );

        $this->assertSame(
            'POST',
            $request2->getMethod()
        );
    }

    public function testWithMethodInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('HTTP method `invalid method` is not valid.');

        $request = new Request();
        $request->withMethod('invalid method');
    }

    public function testWithRequestTarget(): void
    {
        $request1 = new Request();
        $request2 = $request1->withRequestTarget('/new-target');

        $this->assertNotSame(
            $request1,
            $request2
        );

        $this->assertSame(
            '/new-target',
            $request2->getRequestTarget()
        );
    }

    #[DataProvider('invalidRequestTargetProvider')]
    public function testWithRequestTargetInvalid(string $target): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid request target.');

        $this->request->withRequestTarget($target);
    }

    public function testWithUri(): void
    {
        $uri1 = new Uri();
        $uri2 = new Uri();

        $request1 = new Request($uri1);
        $request2 = $request1->withUri($uri2);

        $this->assertNotSame(
            $request1,
            $request2
        );

        $this->assertSame(
            $uri2,
            $request2->getUri()
        );
    }

    public function testWithUriHostDelimiter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid URI host.');

        $uri = $this->createStub(UriInterface::class);
        $uri->method('getHost')
            ->willReturn('example.com/path');

        $this->request->withUri($uri);
    }

    public function testWithUriInvalidHost(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs("Header value `example.com\n` is not valid.");

        $uri = $this->createStub(UriInterface::class);
        $uri->method('getHost')
            ->willReturn("example.com\n");

        $this->request->withUri($uri);
    }

    public function testWithUriInvalidPort(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('URI port must be between 1 and 65535.');

        $uri = $this->createStub(UriInterface::class);
        $uri->method('getHost')
            ->willReturn('example.com');
        $uri->method('getPort')
            ->willReturn(65536);

        $this->request->withUri($uri);
    }

    public function testWithUriPreserveHost(): void
    {
        $uri1 = new Uri('https://example.com');
        $uri2 = new Uri('https://test.com');

        $request1 = new Request($uri1);
        $request2 = $request1->withUri($uri2, true);

        $this->assertNotSame(
            $request1,
            $request2
        );

        $this->assertArraysAreIdentical(
            [
                'example.com',
            ],
            $request2->getHeader('host')
        );
    }

    public function testWithUriUpdateHost(): void
    {
        $uri1 = new Uri('https://example.com');
        $uri2 = new Uri('https://test.com');

        $request1 = new Request($uri1);
        $request2 = $request1->withUri($uri2, false);

        $this->assertNotSame(
            $request1,
            $request2
        );

        $this->assertArraysAreIdentical(
            [
                'test.com',
            ],
            $request2->getHeader('host')
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->uri = new Uri('https://test.com/path?a=1&b=2');
        $this->request = new Request($this->uri, [
            'method' => 'post',
            'body' => 'test',
            'headers' => [
                'test' => 'value',
            ],
            'protocolVersion' => '2.0',
        ]);
    }
}
