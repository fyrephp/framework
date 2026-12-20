<?php
declare(strict_types=1);

namespace Tests\TestCase\Http;

use Fyre\Http\Message;
use Fyre\Http\Response;
use Fyre\Http\Stream;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    protected Response $response;

    /**
     * @return array<string, array{string}>
     */
    public static function invalidReasonPhraseProvider(): array
    {
        return [
            'carriage return' => ["Bad\rRequest"],
            'control character' => ["Bad\x1FRequest"],
            'delete' => ["Bad\x7FRequest"],
            'line feed' => ["Bad Request\n"],
            'null byte' => ["Bad\0Request"],
        ];
    }

    public function testConstructor(): void
    {
        $response = new Response([
            'body' => 'test',
            'headers' => [
                'test' => 'value',
            ],
            'protocolVersion' => '2.0',
            'statusCode' => 400,
            'reasonPhrase' => 'Something went wrong',
        ]);

        $body = $response->getBody();

        $this->assertInstanceOf(
            Stream::class,
            $body
        );

        $this->assertSame(
            'test',
            $body->getContents()
        );

        $this->assertArraysAreIdentical(
            [
                'value',
            ],
            $response->getHeader('test')
        );

        $this->assertSame(
            '2.0',
            $response->getProtocolVersion()
        );

        $this->assertSame(
            400,
            $response->getStatusCode()
        );

        $this->assertSame(
            'Something went wrong',
            $response->getReasonPhrase()
        );
    }

    #[DataProvider('invalidReasonPhraseProvider')]
    public function testConstructorInvalidReasonPhrase(string $reasonPhrase): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid HTTP reason phrase.');

        new Response(['reasonPhrase' => $reasonPhrase]);
    }

    public function testGetReasonPhrase(): void
    {
        $response1 = new Response();
        $response2 = $response1->withStatus(400);

        $this->assertSame(
            'Bad Request',
            $response2->getReasonPhrase()
        );
    }

    public function testGetStatusCode(): void
    {
        $response = new Response();

        $this->assertSame(
            200,
            $response->getStatusCode()
        );
    }

    public function testMessage(): void
    {
        $response = new Response();

        $this->assertInstanceOf(
            Message::class,
            $response
        );
    }

    public function testWithStatus(): void
    {
        $response1 = new Response();
        $response2 = $response1->withStatus(400, 'Something went wrong');

        $this->assertNotSame(
            $response1,
            $response2
        );

        $this->assertSame(
            400,
            $response2->getStatusCode()
        );

        $this->assertSame(
            'Something went wrong',
            $response2->getReasonPhrase()
        );
    }

    public function testWithStatusInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Status code `600` is not valid.');

        $response = new Response();
        $response->withStatus(600);
    }

    #[DataProvider('invalidReasonPhraseProvider')]
    public function testWithStatusInvalidReasonPhrase(string $reasonPhrase): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid HTTP reason phrase.');

        $response = new Response();
        $response->withStatus(400, $reasonPhrase);
    }

    public function testWithStatusReasonPhrase(): void
    {
        $response = new Response()->withStatus(200, "Café\tOK");

        $this->assertSame(
            "Café\tOK",
            $response->getReasonPhrase()
        );
    }
}
