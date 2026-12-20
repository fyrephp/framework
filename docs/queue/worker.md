# Queue Worker

Run `Fyre\Queue\Worker` to process queued jobs outside the request that created them. Use the `queue:worker` command to run a worker from the terminal or under a process supervisor.

## Table of Contents

- [Start here](#start-here)
- [Running the worker](#running-the-worker)
- [Job outcomes](#job-outcomes)
- [Lifecycle events](#lifecycle-events)
- [Worker options](#worker-options)
- [Behavior notes](#behavior-notes)
- [Related](#related)

## Start here

[Configure a queue](index.md#configuring-queue-handlers) and [push a job](index.md#pushing-jobs). Start a worker with the same `config` and `queue` values as the job. Workers require `ext-pcntl` for signal handling.

## Running the worker

Run [`queue:worker`](../console/commands.md#queueworker) from your application root. With no options, it processes the `default` queue on the `default` handler.

```bash
./bin/fyre queue:worker
```

For a separate email queue, start another process. This worker stops after an hour.

```bash
./bin/fyre queue:worker --queue=emails --max-runtime=3600
```

| Option | Purpose |
| --- | --- |
| `--config` | select a configured queue handler |
| `--queue` | select the queue name within that handler |
| `--max-jobs` | stop after this many jobs |
| `--max-runtime` | stop after this many seconds |

The command runs in the foreground and reports when the worker starts and stops normally. Use a process supervisor to restart it after a failure or a planned stop. Run separate workers for queues with different priorities.

To adjust polling delays, [run a worker directly](#worker-options).

## Job outcomes

Each worker job runs through the container, so job arguments can be passed by name and services can be resolved by type hint.

The worker handles results like this:

- Invalid messages are skipped and emit `Queue.invalid`.
- Expired messages are dropped silently.
- Returning `false` marks the job as failed and emits `Queue.failure`.
- Throwing an exception marks the job as failed and emits `Queue.exception`.
- Any other return value marks the job as successful and emits `Queue.success`.

When a failure is retryable, the job's `backoff` option controls when it becomes available again. When retries are exhausted or disabled, the built-in handlers retain the job and its failure metadata for inspection, retry, or removal. See [Recovering failed jobs](index.md#recovering-failed-jobs).

Before each valid job runs, the worker clears scoped container services so each job gets a fresh scoped state; see [Container](../core/container.md).

There is no built-in per-job timeout. If jobs call external systems, set timeouts in those clients and let your process supervisor restart stuck workers if needed.

With [DatabaseQueue](index.md#database) and [RedisQueue](index.md#redis), a job that is not settled within the handler's `visibilityTimeout` can be delivered to another worker. Set the timeout longer than the longest expected job runtime.

## Lifecycle events

The worker dispatches these events through the event system:

- `Queue.start` - `message`
- `Queue.success` - `message`
- `Queue.failure` - `message`, `shouldRetry`
- `Queue.exception` - `message`, `exception`, `shouldRetry`
- `Queue.invalid` - `message`

`shouldRetry` is the boolean return value from `Queue::fail($message, $exception)`. Failures caused by a `false` return do not pass an exception.

When you register listeners with `EventManager::on()`, the `Event` object is passed first, followed by the values listed above.

```php
use Fyre\Event\Event;
use Fyre\Queue\Message;

$eventManager->on('Queue.failure', static function(
    Event $event,
    Message $message,
    bool $shouldRetry,
): void {
    log_message('debug', 'Queue failure (retry='.(int) $shouldRetry.'): '.$message->getHash());
});

$eventManager->on('Queue.exception', static function(
    Event $event,
    Message $message,
    \Throwable $exception,
    bool $shouldRetry,
): void {
    log_message('error', 'Queue exception: '.$exception->getMessage());
});
```

Listener classes can use queue-specific attributes instead of event-name strings:

- `#[OnStart]` listens to `Queue.start`
- `#[OnSuccess]` listens to `Queue.success`
- `#[OnFailure]` listens to `Queue.failure`
- `#[OnException]` listens to `Queue.exception`
- `#[OnInvalid]` listens to `Queue.invalid`

Each attribute accepts an optional event priority. The listener method receives the same arguments shown above, including the `Event` object first.

```php
use Fyre\Event\Event;
use Fyre\Event\EventListenerInterface;
use Fyre\Queue\Events\OnSuccess;
use Fyre\Queue\Message;

final class QueueListener implements EventListenerInterface
{
    #[OnSuccess]
    public function success(Event $event, Message $message): void
    {
        // ...
    }
}

$eventManager->addListener(new QueueListener());
```

For broader event-listener patterns, see [Event Listeners](../events/listeners.md).

## Worker options

Pass worker options as the fourth argument when you construct `Worker` directly:

- `config` (`string`) - queue handler config key (default: `default`)
- `queue` (`string`) - queue name to poll (default: `default`)
- `maxJobs` (`int`) - maximum number of jobs before stopping (default: `0`, unlimited)
- `maxRuntime` (`int`) - maximum runtime in seconds before stopping (default: `0`, unlimited)
- `rest` (`int`) - microseconds to sleep after processing a job (default: `10000`)
- `sleep` (`int`) - microseconds to sleep when no job is available (default: `1_000_000`)

```php
use Fyre\Queue\Worker;

$worker = new Worker($container, $queueManager, $eventManager, [
    'queue' => 'emails',
    'maxJobs' => 100,
    'maxRuntime' => 3600,
    'rest' => 10000,
    'sleep' => 1_000_000,
]);

$worker->run();
```

Use `runOnce()` to poll and process at most one available message without sleeping or installing signal handlers. It returns `true` when a message was found, including an invalid or expired message, and `false` when no job was reserved.

```php
if (!$worker->runOnce()) {
    // No message was available.
}
```

## Behavior notes

- `Worker::run()` is not re-entrant, so calling it again on the same instance while it is already running does nothing.
- `Worker::runOnce()` does not apply `maxJobs`, `maxRuntime`, `rest`, or `sleep`.
- Stop signals are handled gracefully: the worker finishes the current job and then exits the loop.
- `maxJobs` counts only jobs that actually reach execution. Invalid and expired messages do not increment the counter.
- Retries mean a job may run more than once, so design queue jobs to be idempotent.
- A positive message `backoff` delays a retry without blocking the worker.

## Related

- [Deployment](../deployment.md)
- [Queue](index.md)
- [Console Commands](../console/commands.md)
- [Events](../events/index.md)
- [Container](../core/container.md)
