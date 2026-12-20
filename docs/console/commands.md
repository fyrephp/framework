# Console Commands

Use console commands to run framework tasks such as migrations and queue workers, scaffold files with `make:*`, and add your own CLI tasks.

## Table of Contents

- [Running commands](#running-commands)
- [Built-in commands](#built-in-commands)
  - [Cache commands](#cache-commands)
  - [Database commands](#database-commands)
  - [Queue commands](#queue-commands)
  - [Routing commands](#routing-commands)
  - [Scheduling commands](#scheduling-commands)
  - [Make commands](#make-commands)
- [Writing custom commands](#writing-custom-commands)
  - [Creating a command](#creating-a-command)
  - [Defining options](#defining-options)
  - [Implementing `run()`](#implementing-run)
- [Behavior notes](#behavior-notes)
- [Related](#related)

## Running commands

Run `./bin/fyre` from the application root. The [application skeleton](../getting-started.md#create-an-application) provides this command. For a standalone installation, [create a CLI entry point](../getting-started.md#cli-entry-point) first.

```bash
./bin/fyre db:migrate --dry-run
```

With the framework's CLI error handling enabled, an uncaught exception is printed and terminates the process with exit status `1`.

To invoke commands from PHP, pass a CLI-style argument list to `CommandRunner::handle()`:

```php
$exitCode = $commandRunner->handle($_SERVER['argv']);
```

The first `argv` value is the script name. If you build an `argv` array manually, the first value can be any placeholder.

Use `CommandRunner::run()` when you already have a command alias and parsed argument values:

```php
$exitCode = $commandRunner->run('db:migrate', [
    'db' => 'default',
]);
```

If no alias is provided, `handle()` displays usage, global options, and the available command list. The same help is available with `--help` or `-h`:

```bash
./bin/fyre
./bin/fyre --help
./bin/fyre -h
```

Pass `--help` or `-h` after a command alias to display its description, usage, and option metadata without validating arguments or prompting for input:

```bash
./bin/fyre db:migrate --help
```

Display the installed framework version with `--version` or `-V`:

```bash
./bin/fyre --version
./bin/fyre -V
```

The `help` and `h` option keys are reserved for command help. The global `--version` and `-V` forms are recognized in the command position, before any command arguments.

Command input follows a few simple rules:

- `--name value` and `--name=value` are both supported
- options without a value are treated as `true` for boolean flags. An optional string or numeric option supplied without a value stops execution with an error
- `-o value` is supported when the option key is a single character
- unknown named options produce an error
- close matches are suggested, but never substituted, for unknown commands and option names
- positional values are matched to option keys in the order the command defines them

For example, `db:rollback default 2 --steps 5` resolves as `db = default`, `batches = 2`, `steps = 5`.

## Built-in commands

### Cache commands

#### `cache:clear`

Clears entries from a [configured cache](../cache/index.md#clearing-entries) and keeps its configuration. Omit the name to use `default`.

```bash
./bin/fyre cache:clear
./bin/fyre cache:clear pages
./bin/fyre cache:clear --config=pages
```

The command runs without prompting. Check the handler settings before clearing shared storage. An allowed flush can clear an entire Redis database or Memcached server. A missing configuration, disabled cache or failed clear returns exit code `1`.

### Database commands

#### `db:lock:purge`

Removes expired database lock rows. Expired rows are not removed automatically, but they do not prevent their lock names from being acquired again. Run this command manually or [on a schedule](scheduling.md#schedule-a-command) for housekeeping. If lock storage has not been initialized, the command exits successfully without creating it.

Options:

- `db` (`string`): connection key (default: `ConnectionManager::DEFAULT`)

```bash
./bin/fyre db:lock:purge --db=default
```

#### `db:lock:setup`

Initializes database lock storage. Run this once for each connection that uses `Connection::lock()` outside the migration runner.

Options:

- `db` (`string`): connection key (default: `ConnectionManager::DEFAULT`)

```bash
./bin/fyre db:lock:setup --db=default
```

#### `db:migrate`

Runs pending application migrations by default.

Options:

- `db` (`string`): connection key (default: `ConnectionManager::DEFAULT`)
- `plugin` (`string`) selects one plugin by name
- `all` (`bool`) includes the application and plugins that registered migrations. See [plugin migration order and rollback limits](../database/migrations.md#plugin-migrations).
- `lockExpires` (`int`): migration lock lifetime in seconds (default: `300`)
- `dryRun` (`bool`): display the ordered `up` plan without executing migrations (default: `false`)

```bash
./bin/fyre db:migrate --dry-run
./bin/fyre db:migrate --lock-expires=600
```

See [Database migrations](../database/migrations.md) for the migration workflow itself.

#### `db:queue:setup`

Initializes the job and statistics tables for the [database queue](../queue/index.md#database). Run it once per database connection. Running it again preserves existing jobs and counters.

Use `--db` to select the database connection matching the handler’s `connectionKey`. It defaults to `default`.

```bash
./bin/fyre db:queue:setup --db=default
```

#### `db:rollback`

Rolls back previously applied migrations.

Options:

- `db` (`string`): connection key (default: `ConnectionManager::DEFAULT`)
- `plugin` (`string`) selects one plugin by name
- `all` (`bool`) includes the application and plugins that registered migrations. See [plugin migration order and rollback limits](../database/migrations.md#plugin-migrations).
- `batches` (`int|null`): number of batches to roll back (default: `1`)
- `steps` (`int|null`): number of migrations to roll back (default: `null`)
- `lockExpires` (`int`): migration lock lifetime in seconds (default: `300`)
- `dryRun` (`bool`): display the ordered `down` plan without executing migrations (default: `false`)

```bash
./bin/fyre db:rollback --dry-run
./bin/fyre db:rollback --lock-expires=600
```

#### `db:seed`

Runs a named [database seeder](../database/seeders.md) using the application's configured connections. Supply the name without the `Seeder` suffix. Each invocation runs the seeder again. A failure identifies the seeder on stderr and returns exit code `1`.

```bash
./bin/fyre db:seed Demo
```

#### `db:status`

Displays every discovered or recorded migration with its status and batch. A status of `up` means the migration is discovered and recorded, `down` means it is discovered but not recorded, and `missing` means it is recorded but its implementation cannot be discovered.

Options:

- `db` (`string`): connection key (default: `ConnectionManager::DEFAULT`)
- `plugin` (`string`) selects one plugin by name
- `all` (`bool`) includes the application and plugins that registered migrations. See [plugin migration order and rollback limits](../database/migrations.md#plugin-migrations).

```bash
./bin/fyre db:status --db=default
```

### Queue commands

#### `queue:failed`

Displays retained terminal failures for a queue, ordered from newest to oldest. Failure timestamps are displayed in UTC.

Options:

- `config` (`string`): queue handler config key (default: `QueueManager::DEFAULT`)
- `queue` (`string`): queue name (default: `Queue::DEFAULT`)
- `class` (`string|null`): limit output to one job class

```bash
./bin/fyre queue:failed --config=default --queue=default
```

#### `queue:purge`

Removes retained failures without retrying them. If IDs are omitted, all failures matching the queue and optional class filter are selected. The command requests confirmation whenever at least one failure matches.

Options:

- `ids` (`string|null`): comma-separated failed job IDs; may be supplied as the first positional value
- `config` (`string`): queue handler config key (default: `QueueManager::DEFAULT`)
- `queue` (`string`): queue name (default: `Queue::DEFAULT`)
- `class` (`string|null`): limit removal to one job class
- `force` (`bool`): skip confirmation (default: `false`)

```bash
./bin/fyre queue:purge 0123456789abcdef0123456789abcdef,abcdef0123456789abcdef0123456789 --queue=emails
./bin/fyre queue:purge --ids=0123456789abcdef0123456789abcdef,abcdef0123456789abcdef0123456789 --queue=emails
./bin/fyre queue:purge --queue=emails --class='App\Jobs\SendEmailJob'
./bin/fyre queue:purge --queue=emails --force
```

#### `queue:retry`

Requeues retained failed jobs and removes each retained record when enqueueing succeeds. If IDs are omitted, all failures matching the queue and optional class filter are selected. The command requests confirmation whenever at least one failure matches.

Options:

- `ids` (`string|null`): comma-separated failed job IDs; may be supplied as the first positional value
- `config` (`string`): queue handler config key (default: `QueueManager::DEFAULT`)
- `queue` (`string`): queue name (default: `Queue::DEFAULT`)
- `class` (`string|null`): limit retries to one job class
- `force` (`bool`): skip confirmation (default: `false`)

```bash
./bin/fyre queue:retry 0123456789abcdef0123456789abcdef,abcdef0123456789abcdef0123456789 --queue=emails
./bin/fyre queue:retry --ids=0123456789abcdef0123456789abcdef,abcdef0123456789abcdef0123456789 --queue=emails
./bin/fyre queue:retry --queue=emails --class='App\Jobs\SendEmailJob'
./bin/fyre queue:retry --queue=emails --force
```

#### `queue:worker`

Starts a queue worker.

Options:

- `config` (`string`): queue handler config key (default: `QueueManager::DEFAULT`)
- `queue` (`string`): queue name to poll (default: `Queue::DEFAULT`)
- `maxJobs` (`int`): maximum number of jobs to process before stopping (default: `0`)
- `maxRuntime` (`int`): maximum runtime in seconds before stopping (default: `0`)

```bash
./bin/fyre queue:worker
./bin/fyre queue:worker --max-runtime=60
```

See [Queue Worker](../queue/worker.md) for worker behavior and lifecycle details.

#### `queue:stats`

Displays queue stats.

Options:

- `config` (`string|null`): limit output to one queue handler config key
- `queue` (`string|null`): limit output to one queue name

```bash
./bin/fyre queue:stats
./bin/fyre queue:stats --config=default
```

### Routing commands

#### `route:list`

Lists registered routes in matching order, including [discovered routes](../routing/router.md#route-attributes-and-discovery). Each row shows the HTTP methods, path, alias, destination, route middleware and whether the route requires a signature. Routes without an explicit method list show the router's default methods.

```bash
./bin/fyre route:list
```

#### `route:match`

Shows the route that matches an HTTP method and URL without checking signatures, running middleware or dispatching the destination. Include the application's base path and use an absolute URL for routes constrained by scheme, host or port.

```bash
./bin/fyre route:match GET /posts/42
./bin/fyre route:match HEAD 'https://example.com/app/posts/42?preview=1'
```

The command returns exit code `1` if no route matches. If the path matches a different method, the error lists the allowed methods.

### Scheduling commands

#### `schedule:list`

Lists each [scheduled task](scheduling.md) with its time zone and next run time. This loads `config/schedule.php` without running tasks or acquiring locks.

```bash
./bin/fyre schedule:list
```

#### `schedule:run`

Runs commands and dispatches jobs due in the current minute. Set up [one cron entry](scheduling.md#schedule-a-command) to invoke it every minute. The command continues after individual failures and returns exit code `1` if any task failed.

```bash
./bin/fyre schedule:run
```

### Make commands

`make:*` commands generate common application files from framework stubs. They create missing directories and, by default, do not overwrite existing files. Pass `--force` to overwrite an existing target.

Successful `make:*` commands print the path of each generated file. `make:model` prints paths after all files have been written.

Namespace-based generators write to the first matching configured namespace path. Template-style generators write beneath the resolved template path and support dot notation such as `admin.posts.index`.

Common generators:

- `make:command` - generate a console command class
- `make:config` - generate a config file
- `make:controller` - generate a controller class
- `make:entity` - generate an entity class
- `make:enum` - generate an enum class
- `make:factory` - generate an [entity factory](../orm/factories.md) for a model alias under `App\Factories`
- `make:fixture` - generate a fixture class; pass `--data` to include existing model data (`--limit` defaults to `10`)
- `make:form` - generate a form class
- `make:helper` - generate a helper class
- `make:job` - generate a job class
- `make:lang` - generate a language file
- `make:layout` - generate a layout template
- `make:middleware` - generate a middleware class
- `make:migration` - generate a migration class
- `make:model` - generate a model class
- `make:policy` - generate a policy class
- `make:seeder` - generate a [database seeder](../database/seeders.md) in the first registered seeder namespace
- `make:cell` - generate a cell class
- `make:cell_template` - generate a cell template
- `make:element` - generate an element template
- `make:template` - generate a template
- `make:test` - generate a test case

When schema fields are included, `make:entity` maps `date`, `datetime`, and `time` columns to matching `Date`, `DateTime`, and `Time` property types and adds the required imports.

`make:model` infers [composite relationship keys](../orm/relationships.md#composite-relationship-keys) from foreign key constraints. It preserves the order of column pairs and sets `bindingKey` when the referenced columns differ from the primary key. A unique foreign key produces a `HasOne` relationship on the parent. Otherwise, the parent gets `HasMany`.

For `ManyToMany`, the junction must have two foreign keys and a primary key or unique index covering their combined columns. The keys can share a column. For example, `(tenant_id, order_id)` and `(tenant_id, product_id)` can share a unique index on `(tenant_id, order_id, product_id)`. The junction may contain additional columns.

Many-to-many relationships use the target model alias, such as `Tags`. When both keys reference the same table, the conventional key identifies the source and the other key supplies the role. For example, `user_id` and `blocked_user_id` referencing `users` produce a `BlockedUsers` relationship.

If a many-to-many target key differs from the target’s primary key, the generator warns and leaves the relationship for manual configuration through the junction’s `BelongsTo` relationship. It also warns and omits relationships with conflicting aliases. Define those relationships with distinct aliases and configure junctions with more than two foreign keys manually.

```bash
./bin/fyre make:controller Posts
./bin/fyre make:enum Status --cases=Draft:draft,Published:published
./bin/fyre make:enum State --cases=Draft,Published
./bin/fyre make:fixture Items --data --limit=25
./bin/fyre make:migration CreatePosts
./bin/fyre make:template admin.posts.index
```

`make:enum` defaults to `App\Enums`. The `--cases` option accepts comma-separated case names for unit enums, or `Case:value` pairs for string-backed enums.

## Writing custom commands

### Creating a command

If you are using the usual application setup, place commands in `App\Commands`. If you want to load commands from another namespace, register it with `addNamespace()`:

```php
$commandRunner->addNamespace('Plugin\Commands');
```

Create a command class that:

- extends `Fyre\Console\Command`
- ends with `Command`
- defines an alias, description, and options
- implements `run()`

If `$alias` is `null`, the alias is generated from the class name.

Example:

```php
namespace App\Commands;

use Fyre\Cache\CacheManager;
use Fyre\Console\Command;
use Fyre\Console\Console;
use Override;

class ClearCacheCommand extends Command
{
    #[Override]
    protected readonly string|null $alias = 'app:clear-cache';

    #[Override]
    protected readonly string $description = 'Delete a cache key.';

    #[Override]
    protected readonly array $options = [
        'cache' => [
            'help' => 'Cache configuration to use.',
            'default' => 'default',
        ],
        'key' => [
            'help' => 'Cache key to delete.',
            'text' => 'Please enter the cache key',
            'required' => true,
        ],
        'force' => [
            'help' => 'Skip the confirmation prompt.',
            'as' => 'boolean',
            'default' => false,
        ],
    ];

    public function __construct(
        Console $io,
        protected CacheManager $cacheManager,
    ) {
        parent::__construct($io);
    }

    public function run(string $cache, string $key, bool $force): int
    {
        if (!$force && !$this->io->confirm('Delete cache key "'.$key.'"?', false)) {
            return static::CODE_SUCCESS;
        }

        $this->cacheManager->use($cache)->delete($key);
        $this->io->success('Deleted: '.$key);

        return static::CODE_SUCCESS;
    }
}
```

Run it through the CLI:

```bash
./bin/fyre app:clear-cache --cache=default --key=posts.42
```

### Defining options

Command options come from the command's `$options` property. Each option key maps to either:

- a string, used as prompt text for a required value
- an array of option metadata

Supported metadata keys:

- `help` (`string`) - description displayed in command help
- `text` (`string`) - interactive prompt text
- `required` (`bool`) - whether a value must be provided
- `values` (`array|null`) - allowed values
- `as` (`string`) - parse type (defaults to `string`)
- `default` (`mixed`) - default value when omitted

### Implementing `run()`

`run()` should accept the input values your command needs.

- parameter names that match option keys receive parsed option values
- constructor injection is a good place for shared services and `$this->io`
- `run()` parameters are a good place for per-invocation command input

Adding or removing a namespace clears the cached command list. The next lookup discovers commands from the updated namespaces.

## Behavior notes

- `clear()` also removes registered namespaces, so add them again before rediscovering commands.
- `queue:worker` runs in the foreground and requires `ext-pcntl` for signal handling.
- `make:*` commands do not overwrite existing files unless you pass `--force`.

## Related

- [Console](index.md)
- [Console I/O](console.md)
- [Database migrations](../database/migrations.md)
- [Queue](../queue/index.md)
- [Queue Worker](../queue/worker.md)
