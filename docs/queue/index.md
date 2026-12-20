# Queue

Move slow or retryable work, such as sending email or generating reports, to a queue. A worker processes each job separately from the request or command that submitted it.

## Table of Contents

- [Start here](#start-here)
- [Queue overview](#queue-overview)
- [Configuring queue handlers](#configuring-queue-handlers)
  - [Base handler options](#base-handler-options)
  - [Example configuration](#example-configuration)
- [Built-in queue handlers](#built-in-queue-handlers)
  - [Database](#database)
  - [Redis](#redis)
  - [Signing queue messages](#signing-queue-messages)
- [Writing jobs](#writing-jobs)
- [Pushing jobs](#pushing-jobs)
  - [Message options](#message-options)
- [Processing jobs](#processing-jobs)
- [Inspecting queues](#inspecting-queues)
- [Recovering failed jobs](#recovering-failed-jobs)
- [Lifecycle events](#lifecycle-events)
- [Behavior notes](#behavior-notes)
- [Related](#related)

## Start here

1. [Configure a queue handler](#configuring-queue-handlers) in your application.
2. [Write a job](#writing-jobs) with a `run()` method that your workers can autoload.
3. [Push the job](#pushing-jobs) with `QueueManager::push()` or `queue()`.
4. [Start a worker](worker.md#running-the-worker) for the same queue.
5. [Inspect queue statistics](#inspecting-queues) and [recover failed jobs](#recovering-failed-jobs).

## Queue overview

Use `config` to choose a handler and `queue` to separate workloads on that handler. Each option defaults to `default`. This example sends a [welcome email job](#writing-jobs) to the `emails` queue on the default handler.

```php
use App\Jobs\SendWelcomeEmailJob;
use Fyre\Queue\QueueManager;

$queues = app(QueueManager::class);

$queues->push(SendWelcomeEmailJob::class, [
    'email' => 'user@example.com',
], [
    'queue' => 'emails',
]);
```

The [`queue()` helper](../core/helpers.md) accepts the same class name, arguments, and options.

## Configuring queue handlers

Configure handlers under `Queue` in `config/app.php`. The [application skeleton](../getting-started.md#create-an-application) defines `Queue.default` with `RedisQueue`. Set `REDIS_HOST`, `REDIS_PORT`, and `REDIS_PASSWORD` for your Redis server.

### Base handler options

These options apply to all handlers:

- `className` (`class-string`) - handler class name, which must extend `Queue`

Both built-in handlers use these options.

- `signingKey` defaults to `null`. Set a non-empty string shared by producers and workers to enable [message signing](#signing-queue-messages).
- `visibilityTimeout` defaults to `300` seconds. Use a positive integer longer than the expected job runtime. Integer strings from environment variables are accepted.

Other options depend on the selected handler.

### Example configuration

```php
use Fyre\Queue\Handlers\RedisQueue;

return [
    'Queue' => [
        'default' => [
            'className' => RedisQueue::class,
            'host' => '127.0.0.1',
            'port' => 6379,
        ],
    ],
];
```

Use `QueueManager::use()` to get a shared handler for one of those config keys:

```php
$queue = $queues->use('default');
$stats = $queue->stats();
```

If you need a one-off handler without storing it under a config key, pass its options directly to `QueueManager::build()`. Runtime configuration is available through `getConfig()` and `setConfig()`; `setConfig()` requires a key that has not already been registered.

## Built-in queue handlers

### Database

Use `DatabaseQueue` to run the existing worker and queue commands on a configured database connection. Producers and workers must connect to the same database. For SQLite, use a shared database file so separate processes see the same jobs.

```php
use Fyre\Queue\Handlers\DatabaseQueue;

return [
    'Queue' => [
        'default' => [
            'className' => DatabaseQueue::class,
            'connectionKey' => 'default',
            'visibilityTimeout' => 300,
            'signingKey' => env('QUEUE_SIGNING_KEY'),
        ],
    ],
];
```

Run [`db:queue:setup`](../console/commands.md#dbqueuesetup) once on the selected connection before pushing jobs. This creates `fyre__queue_jobs` and `fyre__queue_stats`. The worker needs read and write access to both tables. Only setup needs schema permissions.

```bash
./bin/fyre db:queue:setup --db=default
./bin/fyre queue:worker --config=default
```

`connectionKey` selects the database connection and defaults to `default`. This is the `--db` value for setup. The worker’s `--config` selects the queue handler.

When a reservation expires, another worker can claim the job with a new token. The previous worker can no longer complete, discard or retry it.

The database clock determines when jobs become available and reservations expire. Use the same database time zone for producers and workers, preferably UTC. Jobs are ordered by `available_at` and then by insertion ID.

Database queues on MySQL, MariaDB and PostgreSQL use `FOR UPDATE SKIP LOCKED` so workers can reserve different jobs concurrently. This requires MySQL 8.0.1+, MariaDB 10.6+ with InnoDB, or PostgreSQL 9.5+.

On SQLite, the worker checks that `available_at` is unchanged when it reserves a job. If another worker gets there first, it tries again, up to three attempts per poll.

The handler uses the configured connection’s transactions. A job pushed inside a transaction on that connection becomes visible to other workers after commit and is removed on rollback. Run the worker outside an application transaction so reservations commit before jobs execute.

### Redis

`RedisQueue` requires `ext-redis` and supports delayed jobs, retries, and queue inspection.

Options:

- `host` (`string`) - Redis host (default: `127.0.0.1`)
- `port` (`int`) - Redis port (default: `6379`)
- `password` (`string|null`) - Redis password (default: `null`)
- `database` (`int|null`) - Redis database index (default: `null`)
- `prefix` (`string`) - prefix for every queue storage key and queue discovery (default: `''`); glob characters (`*`, `?`, `[`, `]`, and `\`) are not allowed
- `timeout` (`int`) - connection timeout in seconds (default: `0`)
- `persist` (`bool`) - whether to use a persistent connection (default: `true`)
- `tls` (`bool`) - whether to connect using `tls://` (default: `false`)
- `ssl` (`array`) - TLS client settings (`key`, `cert`, `ca`)

### Signing queue messages

Both built-in handlers support signing. The skeleton reads `QUEUE_SIGNING_KEY` into `Queue.default.signingKey`. Generate a secret once with `bin2hex(random_bytes(32))`, keep it outside the queue backend, and set the same value on every producer and worker. Leaving the variable empty disables signing because [`env()`](../core/config.md#environment-variables) returns `null`.

To require signing, check for the key in `config/app.php` before returning the configuration. The following example stops startup if the key is missing.

```php
use Fyre\Queue\Handlers\RedisQueue;

$signingKey = env('QUEUE_SIGNING_KEY') ?: throw new RuntimeException('QUEUE_SIGNING_KEY is required.');

return [
    'Queue' => [
        'default' => [
            'className' => RedisQueue::class,
            'signingKey' => $signingKey,
        ],
    ],
];
```

With a key configured, the queue verifies HMAC-SHA256 signatures before deserialization. Workers discard jobs with missing or invalid signatures. Invalid retained failures are excluded from `getFailed()` and cannot be retried. Automatic and manual retries are signed again.

Before enabling signing or changing keys, drain pending, delayed and in-flight jobs and resolve retained failures. For Redis, you can also switch to a fresh `prefix` and drain the old queue separately. A missing or `null` option keeps the unsigned format. An empty string is invalid.

Both handlers use PHP serialization. Restrict access to trusted applications and workers. Signing protects message integrity but leaves job contents readable and cannot prevent deletion or replay.

## Writing jobs

Put the job class in a namespace your application and worker can both autoload. The worker supplies the named `email` argument from the job and resolves `MailManager` from the container. This example uses the [default mailer](../mail/index.md).

```php
namespace App\Jobs;

use Fyre\Mail\MailManager;

class SendWelcomeEmailJob
{
    public function run(MailManager $mail, string $email): void
    {
        $mail->use()->email()
            ->setFrom('no-reply@example.com')
            ->setTo($email)
            ->setSubject('Welcome')
            ->setBodyText('Your account is ready.')
            ->send();
    }
}
```

A job is treated as failed when it returns `false` or throws an exception. Any other return value is treated as success.

## Pushing jobs

Pass job arguments in the second array and delivery options in the third. This example delays indexing for one minute and asks the handler to reject duplicates.

```php
use App\Jobs\SearchIndexJob;

$queues->push(SearchIndexJob::class, [
    'postId' => $postId,
], [
    'config' => 'default',
    'queue' => 'search',
    'delay' => 60,
    'unique' => true,
]);
```

`QueueManager::push()` returns the manager for chaining. Use `QueueManager::enqueue()` with the same arguments to get a boolean result. A handler can reject a duplicate or expired message without raising an error.

To call a method other than `run`, set the `method` option:

```php
use App\Jobs\CacheWarmupJob;

$queues->push(CacheWarmupJob::class, [
    'userId' => $userId,
], [
    'method' => 'handle',
]);
```

### Message options

The most common message options are:

- `method` (`string`) - job method name (default: `run`)
- `config` (`string`) - queue handler config key (default: `default`)
- `queue` (`string`) - logical queue name inside the handler (default: `default`)
- `delay` (`int`) - delay in seconds before the job becomes ready
- `expires` (`int`) - number of seconds before the job expires
- `retry` (`bool`) - whether retries are allowed (default: `true`)
- `maxRetries` (`int`) - maximum total execution attempts, including the initial attempt (default: `5`)
- `backoff` (`int|int[]`) - delay in seconds before each retry; an array selects a delay by retry attempt and reuses its final value (default: `0`)
- `unique` (`bool`) - whether the handler should enforce uniqueness (default: `false`)

For more direct control, you can also set absolute `after` and `before` timestamps instead of `delay` and `expires`.

## Processing jobs

To process the welcome email from the [queue overview](#queue-overview), start a [Queue Worker](worker.md) in a separate terminal from your application root.

```bash
./bin/fyre queue:worker --queue=emails
```

Queues are designed for at-least-once processing. Each built-in handler reserves each popped job until it is completed, failed, or discarded. If the worker stops first, the job becomes available again after `visibilityTimeout` seconds.

A job may run more than once, so prefer idempotent job design and set `visibilityTimeout` longer than the expected job runtime.

When a failed job can be retried, a positive `backoff` places it in the existing delayed queue until the selected delay has elapsed. When retries are disabled or exhausted, the handler retains the message config, failure time, and exception metadata. A job that returns `false` has no exception metadata.

## Inspecting queues

Use `Queue::stats()` to inspect the current queue state and `Queue::queues()` to list known queue names.

```php
$queue = $queues->use();

$queueNames = $queue->queues();
$stats = $queue->stats('search');
```

Both built-in handlers report the following statistics.

- `queued` - messages currently ready for a worker
- `delayed` - messages waiting for their `after` timestamp
- `completed` - successful completions since the statistics were last reset
- `failed` - failed execution attempts since the last reset, including attempts that were retried
- `total` - delivery attempts made available since the last reset, including retries and recovered reservations

The database handler counts delayed jobs and expired reservations as new delivery attempts when a worker claims them.

`reset($queue)` clears the `completed`, `failed`, and `total` counters. `clear($queue)` removes ready, delayed, and reserved jobs together with their uniqueness keys, but leaves statistics and retained terminal failures intact.

You can also inspect queue stats from the CLI using `queue:stats`; see [Console Commands](../console/commands.md#queuestats).

```bash
./bin/fyre queue:stats
./bin/fyre queue:stats --config=default --queue=search
```

## Recovering failed jobs

Use `Queue::getFailed()` to inspect terminal failures retained for a queue. The returned `FailedMessage` records are indexed by their 32-character job ID and remain until they are retried or forgotten.

Use `retryFailed()` to construct and enqueue a fresh `Message` from the stored config. Its retry attempt count starts again at zero, and the retained record is removed only when the message is accepted by the queue. Use `forgetFailed()` to remove a retained record without retrying it.

The same operations are available through the console. `queue:failed` displays the failure time in UTC.

`queue:retry` and `queue:purge` request confirmation whenever at least one failure matches, including when explicit IDs are supplied. Use `--force` to skip confirmation in non-interactive scripts.

```bash
./bin/fyre queue:failed --config=default --queue=search --class='App\Jobs\SearchIndexJob'
./bin/fyre queue:retry 0123456789abcdef0123456789abcdef --config=default --queue=search
./bin/fyre queue:retry --config=default --queue=search --class='App\Jobs\SearchIndexJob'
./bin/fyre queue:purge 0123456789abcdef0123456789abcdef --config=default --queue=search
./bin/fyre queue:purge --config=default --queue=search --class='App\Jobs\SearchIndexJob'
```

Retained exception metadata includes the exception class, message, code, file, line, and stack trace. `FailedMessage::getExceptionCode()` returns `int|string|null`, preserving string SQLSTATE codes from PDO exceptions. It returns `null` when no exception was recorded. Treat access to the queue backend and command output as sensitive.

## Lifecycle events

Listen for these events to track job outcomes.

- `Queue.start` - `message`
- `Queue.success` - `message`
- `Queue.failure` - `message`, `shouldRetry`
- `Queue.exception` - `message`, `exception`, `shouldRetry`
- `Queue.invalid` - `message`

For event listening patterns, see [Events](../events/index.md).

## Behavior notes

- `delay` and `expires` are converted into absolute `after` and `before` timestamps when the `Message` is created.
- Invalid messages are skipped and emit `Queue.invalid`; expired messages are dropped silently.
- `Message::shouldRetry()` increments the retry counter, so call it only once for a given failure.
- `maxRetries` includes the initial execution, so a value of `5` permits the initial attempt and up to four retries.
- An integer `backoff` applies to every retry. An array applies successive delays and reuses its final value when there are more retries than values.
- Each built-in handler holds a message's uniqueness key while it is delayed, queued, processing, or waiting for a retry. The key is removed when the message is completed, permanently failed, or discarded.
- Terminal failure records are separate from the `failed` statistics counter. Resetting statistics does not remove retained failures.
- `RedisQueue` storage is internal to the handler. Drain or clear existing queues before upgrading from a version that used a different storage format.
- Delays and expiries depend on system time, so keep worker hosts time-synced.

## Related

- [Config](../core/config.md)
- [Helpers](../core/helpers.md)
- [Queue Worker](worker.md)
- [Console Commands](../console/commands.md)
- [Events](../events/index.md)
