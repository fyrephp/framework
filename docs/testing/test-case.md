# `TestCase`

Use `Fyre\TestSuite\TestCase` as the base class for framework-powered PHPUnit tests.

It gives each test access to the shared application engine, clears scoped services before each test, and can load fixtures automatically when you opt in.

## Table of Contents

- [Start here](#start-here)
- [Using fixtures](#using-fixtures)
- [Method guide](#method-guide)
  - [`TestCase`](#testcase-1)
- [Behavior notes](#behavior-notes)
- [Related](#related)

## Start here

Extend `TestCase` when your test needs the framework engine or any of the testing traits.

Load your [application bootstrap](../getting-started.md#application-bootstrap) before running the tests. The following example assumes a shared `Engine` instance and a `GET /health` route that returns `OK`.

```php
use Fyre\TestSuite\TestCase;
use Fyre\TestSuite\Traits\IntegrationTestTrait;

final class HealthcheckTest extends TestCase
{
    use IntegrationTestTrait;

    public function testHealthcheck(): void
    {
        $this->get('/health');
        $this->assertResponseEquals('OK');
    }
}
```

## Using fixtures

Declare `$fixtures` on your test class to load fixtures before each test and clean them up afterward.

```php
#[\Override]
protected array $fixtures = ['Users'];
```

For fixture definitions, discovery rules, and examples, see [Fixtures](fixtures.md).

Fixtures require configured `test` or `test_*` write connections. Set up the connection aliases before resolving models; see [Test configuration](configuration.md).

During setup, `TestCase` disables foreign key checks while loading fixture data. During cleanup, it does the same while truncating the fixture tables and any tables implied by configured associations. Foreign key checks are re-enabled even if either operation fails.

## Method guide

### `TestCase`

If the test continues, `skipIf()` returns `false` and `skipUnless()` returns `true`. The optional `$message` defaults to an empty string.

#### **Skip a test when a condition is true** (`skipIf()`)

Arguments:

- `$shouldSkip` (`bool`): whether to skip the test.
- `$message` (`string`): the skip message to display.

```php
$this->skipIf(!extension_loaded('pdo_mysql'), 'pdo_mysql is required for this test.');
```

#### **Skip a test unless a condition is true** (`skipUnless()`)

Arguments:

- `$shouldNotSkip` (`bool`): whether the test can run.
- `$message` (`string`): the skip message to display.

```php
$this->skipUnless(extension_loaded('redis'), 'The Redis extension is required for this test.');
```

## Behavior notes

- `TestCase` uses the existing shared `Engine` instance from `Engine::getInstance()` and does not boot a fresh application by itself.
- `TestCase` calls `$this->app->clearScoped()` in `setUp()`, so scoped services do not leak across tests.

## Related

- [Testing](index.md)
- [Fixtures](fixtures.md)
- [Constraints](constraints.md)
- [Integration Testing](integration.md)
