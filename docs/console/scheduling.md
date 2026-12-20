# Task scheduling

Define recurring [console commands](commands.md) and [queued jobs](../queue/index.md) in one PHP file. One cron entry checks the schedule every minute.

## Table of Contents

- [Schedule a command](#schedule-a-command)
- [Schedule a job](#schedule-a-job)
- [Set the frequency and time zone](#set-the-frequency-and-time-zone)
- [Prevent overlapping runs](#prevent-overlapping-runs)
- [Handle failures](#handle-failures)
- [Test a schedule](#test-a-schedule)

## Schedule a command

Create `config/schedule.php` in your application. The [Engine](../core/engine.md) loads this optional file the first time it resolves `Fyre\Scheduling\Schedule` and provides `$schedule`. Keep the file limited to registering tasks since both schedule commands load it.

This example [purges expired database locks](commands.md#dblockpurge) at 2 am in Brisbane each day.

```php
<?php
declare(strict_types=1);

use Fyre\Scheduling\Frequency;
use Fyre\Scheduling\Schedule;

/** @var Schedule $schedule */
$schedule->command('db:lock:purge', Frequency::dailyAt(2), 'Australia/Brisbane');
```

Check the task names, time zones and next run times without executing any tasks.

```bash
./bin/fyre schedule:list
```

Add one entry to the application user's crontab. Replace `/srv/app` with your application's directory and make sure the cron user has PHP CLI on its `PATH`.

```cron
* * * * * cd /srv/app && ./bin/fyre schedule:run
```

Each invocation takes one snapshot of the current minute and runs the due tasks in registration order. Missed minutes are skipped. Run `./bin/fyre schedule:run` manually only when you intend to execute the tasks due now.

Pass arguments in the same format as [`CommandRunner::run()`](commands.md#running-commands). Each task needs a unique name. The default is the command alias or the job class. Supply `as` to schedule the same command or job more than once.

```php
$schedule->command(
    'db:lock:purge',
    Frequency::weeklyOn(7, 3),
    arguments: ['db' => 'archive'],
    as: 'purge-archive-locks'
);
```

## Schedule a job

Use `job()` to push a message with the usual [job arguments and message options](../queue/index.md#message-options). The example assumes an application job with a `run(string $region)` method.

```php
use App\Jobs\BuildReportJob;
use Fyre\Scheduling\Frequency;

$schedule->job(
    BuildReportJob::class,
    Frequency::everyMinutes(15),
    arguments: ['region' => 'east'],
    options: ['queue' => 'reports'],
    as: 'east-reports'
);
```

Configure the queue handler and [run a worker](../queue/worker.md) for `reports`. A successful dispatch means the queue accepted the message. The worker handles execution, retries and failures. The built-in Redis queue requires `ext-redis`.

## Set the frequency and time zone

Pass a `Fyre\Scheduling\Frequency` as the second argument to `command()` or `job()` and a time zone name as the third. Both arguments are optional. Omitting the frequency schedules the task every minute. Use integers for the local hour (0–23) and minute (0–59).

| Method | When the task runs |
| --- | --- |
| `Frequency::everyMinutes(15)` | At minutes 00, 15, 30 and 45. The interval must divide 60 evenly. |
| `Frequency::hourlyAt(10)` | At ten minutes past each hour. The default minute is 0. |
| `Frequency::dailyAt(2)` | At 2 am. Use `Frequency::dailyAt(2, 30)` for 2:30 am. |
| `Frequency::weeklyOn(1, 9)` | On Monday at 9 am. Weekdays run from Monday (1) to Sunday (7). The hour and minute both default to zero. |

Tasks use PHP's default time zone at registration. You can reuse one frequency across different time zones. During a daylight saving transition, a skipped local minute never runs and a repeated minute is due twice. `schedule:list` shows the next minute strictly after the current one with its UTC offset. Use `timeZone: 'UTC'` for a fixed UTC schedule.

## Prevent overlapping runs

Set `lockExpires` to a positive number of seconds to enable a [shared cache lock](../cache/index.md#cache-locks). Omit it to allow concurrent runs. The `cache` argument selects the cache configuration and defaults to `default`.

```php
$schedule->command('db:lock:purge', Frequency::everyMinutes(5), lockExpires: 900);
```

The lock key depends on the task name. Use the same name, cache backend and prefix on every runner. A file cache needs a shared directory with working file locks. Redis requires `ext-redis` and Memcached requires `ext-memcached`. The array and null handlers cannot coordinate workers. A missing or disabled cache also causes a protected task to fail without running.

The scheduler tries to acquire the lock once. If it is unavailable, the runner reports a skip and moves on. A task releases its lock when it returns or throws. If the process exits early, the lock can remain until its configured expiry. Choose a lifetime longer than the longest expected run. The scheduler does not renew locks. Expiry or cache eviction during a run can let another runner start.

**Overlap protection only lasts while the task holds the lock.** Two invocations in the same minute can both run if the first finishes before the second starts. Use one cron entry across your deployment. For work that must happen only once per occurrence, use a durable application record with a unique key for the task and scheduled instant.

For jobs, the lock covers dispatch only. Use a lock in the job itself if workers must avoid concurrent execution.

## Handle failures

- Supply every required option. Reading console input during a scheduled task throws an exception so a prompt cannot stall the rest of the schedule.
- A nonzero command exit, rejected queue push or exception produces a task-specific error on stderr. The runner continues with later tasks and exits with status `1` if any failed. Successful, skipped and empty runs exit with status `0`.
- Invalid registrations, including duplicate names and invalid times, fail while loading the schedule. Run `schedule:list` before deploying a change.
- Check the named task's output and any partial effects before retrying it directly. Running `schedule:run` again evaluates **all** tasks due in the current minute.

## Test a schedule

Pass a fixed instant to `getDueTasks()` to check which tasks would run without executing them.

```php
use Fyre\Scheduling\Schedule;

$schedule = app(Schedule::class);
$time = new \DateTimeImmutable('2026-05-15 16:00 UTC');

$tasks = $schedule->getDueTasks($time);

$this->assertArrayHasKey('db:lock:purge', $tasks);
```
