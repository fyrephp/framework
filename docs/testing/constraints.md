# Constraints

Use PHPUnit’s `assertThat()` with a constraint to check a response, console output, session data, email, or log messages you already have. For tests that capture these values through a test trait, start with the trait’s assertion methods.

## Table of Contents

- [Start here](#start-here)
- [Available constraints](#available-constraints)
  - [Response](#response)
  - [Console](#console)
  - [Email](#email)
  - [Log](#log)
  - [Session](#session)
- [Behavior notes](#behavior-notes)
- [Related](#related)

## Start here

The following test checks a successful response and a locale stored in `$_SESSION['preferences']['locale']`.

```php
use Fyre\TestSuite\Constraint\Response\StatusCode;
use Fyre\TestSuite\Constraint\Session\SessionEquals;

$this->assertThat($response, new StatusCode(200));

$this->assertThat(
    $_SESSION,
    new SessionEquals('en_US', 'preferences.locale')
);
```

## Available constraints

Constraints are grouped by output type under `Fyre\TestSuite\Constraint\*`.

### Response

Response constraints expect a response object (anything with the relevant methods, such as `getStatusCode()`, `getHeaderLine()`, and `getBody()`).

- `BodyContains`, `BodyNotContains`
- `BodyEquals`, `BodyNotEquals`
- `BodyEmpty`, `BodyNotEmpty`
- `ContentType`
- `CookieEquals`, `CookieSet`, `CookieNotSet`
- `File`
- `HeaderEquals`, `HeaderContains`, `HeaderSet`, `HeaderNotSet`, `HeaderNotContains`
- `StatusCode`, `StatusCodeBetween`

### Console

Console constraints assert against captured console output and exit codes.

- `ContentsContains`, `ContentsNotContains`
- `ContentsContainsRow`
- `ContentsRegExp`
- `ContentsEmpty`
- `ExitCode`

### Email

Email constraints assert against captured sent messages.

- `MailCount`, `NoMailSent`
- `MailSentTo`, `MailSentFrom`, `MailSentWith`
- `MailSubjectContains`
- `MailBodyContains`
- `MailContainsAttachment`

### Log

Log constraints assert against captured log output.

- `LogIsEmpty`
- `LogMessage`
- `LogMessageContains`

### Session

Session constraints assert session values using dot-path keys.

- `SessionEquals`
- `SessionHasKey`, `SessionNotHasKey`
- `FlashMessageEquals`

## Behavior notes

- Response-body constraints cast the body stream to a string. Seekable response bodies are rewound by the stream, so repeated assertions inspect the full body without manual rewinding.

## Related

- [Testing](index.md)
- [`TestCase`](test-case.md)
- [Integration Testing](integration.md)
- [Console Testing](console.md)
- [Email Testing](mail.md)
- [Log Testing](logging.md)
