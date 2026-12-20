<?php
declare(strict_types=1);

namespace Fyre\Http;

use InvalidArgumentException;
use Override;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

use function is_string;
use function preg_match;
use function sprintf;
use function strpbrk;
use function strtoupper;

/**
 * Provides a base implementation of PSR-7 {@see RequestInterface} and populates the `Host`
 * header from the URI when not explicitly provided.
 */
class Request extends Message implements RequestInterface
{
    protected string $method = 'GET';

    protected string|null $requestTarget = null;

    protected UriInterface $uri;

    /**
     * Constructs a Request.
     *
     * @param string|UriInterface|null $uri The request URI.
     * @param array<string, mixed> $options The request options.
     */
    public function __construct(string|UriInterface|null $uri = null, array $options = [])
    {
        parent::__construct($options);

        if (is_string($uri)) {
            $uri = new Uri($uri);
        } else {
            $uri ??= new Uri();
        }

        $options['method'] ??= 'GET';

        $this->method = static::filterMethod($options['method']);
        $this->uri = $uri;

        if (!$this->hasHeader('Host')) {
            $this->updateHostHeader();
        }
    }

    /**
     * Returns the request method.
     *
     * @return string The request method.
     */
    #[Override]
    public function getMethod(): string
    {
        return $this->method;
    }

    /**
     * Returns the request target.
     *
     * If no explicit request target is set, this returns the URI path + query string (or `/`
     * when the path is empty), per PSR-7.
     *
     * @return string The request target.
     */
    #[Override]
    public function getRequestTarget(): string
    {
        if ($this->requestTarget !== null) {
            return $this->requestTarget;
        }

        $target = $this->uri->getPath();
        $query = $this->uri->getQuery();

        if ($target === '') {
            $target = '/';
        }

        if ($query !== '') {
            $target .= '?'.$query;
        }

        return static::filterRequestTarget($target);
    }

    /**
     * Returns the request URI.
     *
     * @return UriInterface The Uri instance.
     */
    #[Override]
    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    /**
     * Returns the new Request instance with the updated method.
     *
     * @param string $method The request method.
     * @return static The new Request instance with the updated method.
     */
    #[Override]
    public function withMethod(string $method): static
    {
        $temp = clone $this;

        $temp->method = static::filterMethod($method);

        return $temp;
    }

    /**
     * Returns the new Request instance with the updated request target.
     *
     * @param string $requestTarget The request target.
     * @return static The new Request instance with the updated request target.
     */
    #[Override]
    public function withRequestTarget(string $requestTarget): static
    {
        $temp = clone $this;

        $temp->requestTarget = static::filterRequestTarget($requestTarget);

        return $temp;
    }

    /**
     * Returns the new Request instance with the updated URI.
     *
     * Note: When `$preserveHost` is false (default) and the new URI has a host, the `Host`
     * header is set to the URI host (including port when present).
     *
     * @param UriInterface $uri The Uri.
     * @param bool $preserveHost Whether to preserve an existing `Host` header.
     * @return static The new Request instance with the updated URI.
     */
    #[Override]
    public function withUri(UriInterface $uri, bool $preserveHost = false): static
    {
        $temp = clone $this;

        $temp->uri = $uri;

        if (!$preserveHost || !$temp->hasHeader('Host')) {
            $temp->updateHostHeader();
        }

        return $temp;
    }

    /**
     * Updates the Host header when the URI provides a host.
     *
     * @throws InvalidArgumentException If the host or port is not valid.
     */
    protected function updateHostHeader(): void
    {
        $host = $this->uri->getHost();

        if ($host === '') {
            return;
        }

        if (strpbrk($host, " \t/?#@\\") !== false) {
            throw new InvalidArgumentException('Invalid URI host.');
        }

        $port = $this->uri->getPort();

        if ($port !== null) {
            Uri::validatePort($port);
            $host .= ':'.$port;
        }

        $this->headers['host'] = static::filterHeaderValue($host);
        $this->headerNames['host'] = 'Host';
    }

    /**
     * Filters the method.
     *
     * Extension methods are supported when they use the HTTP token grammar.
     *
     * @param string $method The method.
     * @return string The filtered method.
     *
     * @throws InvalidArgumentException If the method is not valid.
     */
    protected static function filterMethod(string $method): string
    {
        if (!preg_match('/\A[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/', $method)) {
            throw new InvalidArgumentException(sprintf(
                'HTTP method `%s` is not valid.',
                $method
            ));
        }

        return strtoupper($method);
    }

    /**
     * Filters the request target.
     *
     * @param string $requestTarget The request target.
     * @return string The filtered request target.
     *
     * @throws InvalidArgumentException If the request target is not valid.
     */
    protected static function filterRequestTarget(string $requestTarget): string
    {
        if ($requestTarget === '' || preg_match('/[^\x21-\x7E]/', $requestTarget)) {
            throw new InvalidArgumentException('Invalid request target.');
        }

        return $requestTarget;
    }
}
