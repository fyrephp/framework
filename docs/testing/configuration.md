# Test configuration

Load test settings before you resolve services or models. Set up separate test databases and prepare their schemas in your test bootstrap. Fyre uses the connections you configure, even when you run PHPUnit.

## Table of Contents

- [Test bootstrap](#test-bootstrap)
- [Database connections](#database-connections)
- [Queued jobs](#queued-jobs)
- [Cache](#cache)
- [Error handling](#error-handling)
- [Related](#related)

## Test bootstrap

The [application skeleton](../getting-started.md#application-bootstrap) configures PHPUnit to load `tests/bootstrap.php`. It loads `autoload.php`, adds the test database aliases, disables caching, and hands PHP error handling back to PHPUnit. It also disables CLI error rendering before calling `Application::boot()`.

Add any test overrides before the affected service is resolved. The database, cache, and error handling examples below show the steps already included in the skeleton.

## Database connections

The skeleton reads `Database.test` from the `TEST_DB_*` variables in `config/app.php` independently of the application database settings. Set those variables and prepare the test schema before running fixture tests.

For additional application connections, configure `Database.test_<name>`. If you supply your own bootstrap, define `Database.test` explicitly. Before booting the application or resolving models, add the aliases:

```php
use Fyre\DB\ConnectionManager;
use Fyre\TestSuite\ConnectionHelper;

ConnectionHelper::addTestAliases($app->use(ConnectionManager::class));
```

This maps `default` to `test` and, for example, `reporting` to `test_reporting`. All targets must exist before any aliases are added. A connection that has already been loaded cannot be redirected. Repeating the helper with the same mappings is allowed.

For custom names, use `ConnectionManager::alias($source, $alias)` directly:

```php
use Fyre\DB\ConnectionManager;

$app->use(ConnectionManager::class)->alias('test_reporting', 'reporting');
```

Automatic fixtures require their models' write connections to resolve to configured `test` or `test_*` connections. Setup checks every affected connection before changing data. Cleanup truncates each table through its own write connection, including associated and junction tables.

Check that each connection points to a test database before loading fixtures. A `test_` prefix alone cannot verify the target database.

## Queued jobs

Use `QueueTestTrait` to capture dispatches without connecting to Redis or executing jobs:

```php
use App\Jobs\SendEmail;
use Fyre\Queue\QueueManager;
use Fyre\TestSuite\TestCase;
use Fyre\TestSuite\Traits\QueueTestTrait;

final class EmailJobTest extends TestCase
{
    use QueueTestTrait;

    public function testDispatch(): void
    {
        $this->app->use(QueueManager::class)->push(SendEmail::class, ['userId' => 1], ['queue' => 'emails']);

        $this->assertJobQueued(SendEmail::class, ['userId' => 1], ['queue' => 'emails']);
        $this->assertJobCount(1);
    }
}
```

`QueueTestTrait` captures jobs in memory, even if you have no configured queues. It clears captured messages between tests and restores the original configuration afterward. Use `getQueuedMessages()` to inspect the captured `Message` objects or `assertNoJobsQueued()` to check that nothing was dispatched.

`assertJobQueued()` compares the class, optional exact arguments, and any supplied message options. Delay and expiry options are normalized to `after` and `before` timestamps. The capture handler does not simulate processing, retries, or uniqueness. Test job execution directly, and use an isolated Redis instance to test queue behavior.

For real Redis tests, the application configures a dedicated Redis database and an optional `prefix`. The prefix applies to messages, reservations, failures, uniqueness keys, statistics, and queue discovery. Use a distinct prefix per parallel test process.

## Cache

To disable caching for a test run, call `disable()` in the test bootstrap.

```php
use Fyre\Cache\CacheManager;

$app->use(CacheManager::class)->disable();
```

Subsequent `use()` calls return a null handler even if a real handler was loaded earlier. Re-enabling restores the loaded handler. Previously obtained handler references retain their behavior.

For tests that need a working cache, add `Fyre\TestSuite\Traits\CacheTestTrait` to a framework `TestCase`. It replaces configured caches with enabled, isolated `ArrayCacher` instances and restores the original configuration and enabled state afterward.

Queue and cache traits run after `TestCase::setUp()`. If application boot or fixture setup uses these services, the application bootstrap must configure test handlers before that work starts. Traits cannot replace references already held by other services.

## Error handling

Keep PHPUnit's PHP error handling in place by calling `unregister()` if application bootstrap registered the framework handler. Disable CLI rendering so in-process HTTP tests receive responses:

```php
use Fyre\Core\ErrorHandler;

$app->use(ErrorHandler::class)->unregister();
$app->use(ErrorHandler::class)->disableCli();
```

`IntegrationTestTrait` normally retains error response rendering. Call `$this->disableErrorRendering()` when a test expects the original exception to propagate. The helper rethrows through the existing `Error.beforeRender` event, including middleware inside groups. Logging still occurs before that event. Call `$this->enableErrorRendering()` to restore rendering; test cleanup also removes the helper's listener.

## Related

- [Testing](index.md)
- [Fixtures](fixtures.md)
- [Integration Testing](integration.md)
- [Queues](../queue/index.md)
- [Cache](../cache/index.md)
