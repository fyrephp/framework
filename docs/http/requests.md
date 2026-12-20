# HTTP Requests

Use `Fyre\Http\ServerRequest` to read incoming request data, headers, uploaded files, locale preferences, and request-scoped attributes.

## Table of Contents

- [Start here](#start-here)
- [Getting a server request](#getting-a-server-request)
- [Reading request input](#reading-request-input)
- [Working with uploaded files](#working-with-uploaded-files)
- [Inspecting request context](#inspecting-request-context)
- [Locale and negotiation](#locale-and-negotiation)
- [Request attributes](#request-attributes)
- [Related](#related)

## Start here

In most request-handling code:

- use `getData()` for parsed body values and `getQuery()` for query string values
- use `getUploadedFile()` for uploads and `getAttribute()` for middleware-added context
- use `prefersJson()` or `negotiate()` when the response depends on the request headers
- use `request()` when you need the current request from the container

Requests are immutable, so any `with*` call returns a new instance.

## Getting a server request

The most common way to work with `ServerRequest` is via dependency injection:

```php
use Psr\Http\Message\ServerRequestInterface;

function handle(ServerRequestInterface $request): string
{
    return $request->getMethod();
}
```

This page focuses on the convenience methods Fyre adds on top of the standard request API, such as `getData()`, `getQuery()`, `getClientIp()`, `isSecure()`, `prefersJson()`, and `negotiate()`. If you type-hint `ServerRequestInterface`, you only get the standard request methods.

The `request()` helper resolves the current request from the container (see [Helpers](../core/helpers.md)):

```php
$request = request();
```

`request()` returns the request object when called with no arguments. When called as `request($key, $as)`, it is shorthand for reading parsed body data, equivalent to `$request->getData($key, $as)` when `$request = request()`.

## Reading request input

`ServerRequest` includes convenience accessors for the most common server-side request data:

| Source | Read a value | Read all values |
| --- | --- | --- |
| query parameters | `getQuery($key, $as = null)` | `getQueryParams()` |
| parsed body | `getData($key, $as = null)` | `getParsedBody()` |
| cookies | `getCookie($key, $as = null)` | `getCookieParams()` |
| server parameters | `getServer($key, $as = null)` | `getServerParams()` |
| environment | `getEnv($key, $as = null)` | — |

`getEnv()` reads through `getenv()` rather than `$_ENV`.

The current request resolved by the `Engine` is populated by `ServerRequestFactory::createFromGlobals()`, which imports the corresponding PHP superglobals and uses `php://input` as the request body. `ServerRequest` itself does not read those superglobals or derive its method, headers, URI, or uploaded files from server parameters. See [HTTP Factories](factories.md) for synthetic and non-global request creation.

Most accessors support:

- dot-notation (`post.title`, `user.profile.id`) for nested arrays
- an optional `$as` type identifier (for example `int` or `bool`) to parse values

```php
$title = $request->getData('post.title');
$published = $request->getData('post.published', 'bool') ?? false;

$page = $request->getQuery('page', 'int') ?? 1;
$session = $request->getCookie('session');
```

JSON request bodies are decoded when `getParsedBody()` or `getData()` is first used. Invalid JSON, and JSON that does not decode to an array, throws `BadRequestException`. Form-encoded bodies are parsed from the raw body for `PUT`, `PATCH`, and `DELETE`; other methods use the parsed body supplied when the request was created. For the current SAPI request, `createFromGlobals()` supplies non-empty `$_POST` data.

## Working with uploaded files

Use `getUploadedFile()` with a dot-notation key to read a nested upload. For requests created from PHP globals, `ServerRequestFactory::createFromGlobals()` converts entries in `$_FILES` to `UploadedFile` objects.

To store an avatar, create an application-owned directory outside the web root and map each allowed MIME type to a file extension. `store()` checks the bytes it reads and detects the MIME type with `ext-fileinfo`.

```php
use Fyre\Http\UploadedFile;

$file = $request->getUploadedFile('profile.avatar');

if ($file instanceof UploadedFile && $file->getError() === UPLOAD_ERR_OK) {
    $filename = $file->store(
        '/var/app/uploads',
        allowedTypes: [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
        ],
        maxSize: 5 * 1024 * 1024
    );
}
```

The returned filename consists of a random identifier and the configured extension. The client filename and declared type are ignored. A successful call consumes the upload just like `moveTo()`. The directory must support hard links so the validated file can be stored without overwriting another file.

To save the same upload through a [configured storage handler](../storage/index.md#configure-storage), use `storeTo()` in place of `store()`. It applies the same checks and returns a relative key such as `avatars/2a517e5abf7341839ea0d34e758fd047.jpg`. Pass an empty directory string to store the file at the root.

```php
$key = $file->storeTo(
    storage('uploads'),
    'avatars',
    allowedTypes: [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ],
    maxSize: 5 * 1024 * 1024
);
```

Invalid options throw `InvalidArgumentException`. Both methods throw `RuntimeException` if `ext-fileinfo` is unavailable, the upload failed, the file is too large, the type is disallowed or storage fails. Apply any format-specific checks your application needs, such as decoding and resizing avatars before serving them.

When replacing the upload collection with `withUploadedFiles()`, every leaf value must implement `UploadedFileInterface`.

## Inspecting request context

For common environment-derived checks:

- `getClientIp()` returns `REMOTE_ADDR` by default and can use `X-Forwarded-For` when proxy trust is enabled
- `isSecure()` checks native HTTPS indicators and trusted proxy headers
- `isAjax()` checks `X-Requested-With: XMLHttpRequest`
- `isCli()` checks whether the runtime is `cli`

```php
$clientIp = $request->getClientIp();
$secure = $request->isSecure();
```

If the application runs behind a trusted reverse proxy, enable proxy trust and list the proxies that may supply forwarded headers in the application config:

```php
return [
    'App' => [
        'trustProxy' => true,
        'trustedProxies' => ['127.0.0.1'],
    ],
];
```

`getTrustedProxies()` returns the configured list. With proxy trust enabled, `getClientIp()` walks `X-Forwarded-For` from right to left and returns the first untrusted valid address. `isSecure()` accepts forwarded HTTPS indicators only from a trusted proxy when a list is configured.

If proxy trust is enabled with an empty trusted-proxy list, the rightmost forwarded address is accepted. Configure explicit trusted proxies whenever forwarded headers can reach the application from untrusted clients.

## Locale and negotiation

`ServerRequest` supports language/encoding/content negotiation based on standard HTTP headers.

If `App.supportedLocales` is configured (see [Config](../core/config.md)) and the request includes `Accept-Language`, a locale can be negotiated at construction time. The current locale falls back to the default locale when no specific locale has been selected.

```php
$contentType = $request->negotiate('content', [
    'application/json',
    'text/html',
]);

$prefersJson = $contentType === 'application/json';
```

If you just need a boolean check for the common HTML-vs-JSON case, use `prefersJson()`:

```php
$prefersJson = $request->prefersJson();
```

Negotiation falls back to the first value in your supported list when there is no match (or no header). For `content` negotiation, pass `strictMatch: true` to return an empty string instead of falling back:

```php
$contentType = $request->negotiate('content', [
    'application/json',
    'text/html',
], strictMatch: true);

if ($contentType === '') {
    // No acceptable content type matched.
}
```

`getLocale()` returns the selected locale. `withLocale($locale)` returns a new request and rejects locales that are not listed in `App.supportedLocales`. `getUserAgent()` returns the parsed `UserAgent` for the request's `User-Agent` header.

## Request attributes

Attributes are request-scoped values that are not part of the HTTP message itself. They are commonly used by middleware to attach derived data (matched route, authenticated user, request IDs, and so on).

Attributes are typically written by middleware and read by downstream middleware or handlers.

- `getAttribute($key, $default = null)` reads a value.
- `withAttribute($key, $value)` returns a request with the value added or replaced.
- `withoutAttribute($key)` returns a request without that value.

Router middleware stores matched placeholder values in the `routeArguments` attribute. Binding middleware replaces those values as each argument is resolved, so downstream middleware and handlers receive the bound values. See [Route Bindings](../routing/route-bindings.md).

## Related

- [Deployment](../deployment.md)
- [HTTP Responses](responses.md)
- [HTTP Middleware](middleware.md)
- [Request Handler](request-handler.md)
- [HTTP Factories](factories.md)
- [Sessions](sessions.md)
- [URI](uri.md)
- [User Agents](user-agents.md)
- [Routing](../routing/index.md)
