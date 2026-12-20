# Database Seeders

A seeder populates application data on demand. Use one to create a demo account and posts or to
load reference data after [migrations](migrations.md). Seeders and [entity factories](../orm/factories.md)
work without PHPUnit.

## Table of Contents

- [Create demo data](#create-demo-data)
- [Run seeders in order](#run-seeders-in-order)
- [Make reference data repeatable](#make-reference-data-repeatable)
- [Discovery and failure handling](#discovery-and-failure-handling)

## Create demo data

From the application root, generate a seeder and the two factories it uses.

```bash
./bin/fyre make:seeder Demo
./bin/fyre make:factory Users
./bin/fyre make:factory Posts
```

Return `['name' => 'Ada']` from `UsersFactory::definition()` and use the
[Posts factory definition](../orm/factories.md#define-a-factory) for `PostsFactory`.
In `app/Seeders/DemoSeeder.php`, inject both factories. The example assumes
a `users` table with `id` and `name` and a `posts` table with `id`, `user_id`, `title` and `content`.

```php
<?php
declare(strict_types=1);

namespace App\Seeders;

use App\Factories\PostsFactory;
use App\Factories\UsersFactory;
use Fyre\DB\Seed\Seeder;
use Override;

class DemoSeeder extends Seeder
{
    public function __construct(
        protected UsersFactory $users,
        protected PostsFactory $posts
    ) {}

    #[Override]
    public function run(): void
    {
        $author = $this->users->create();

        $this->posts->published()->createMany(2, [
            'user_id' => $author->get('id'),
        ]);
    }
}
```

Check the application's configured database before running the command. The models use their
usual write connections.

```bash
./bin/fyre db:seed Demo
```

Each successful run adds one author and two posts. A failed author save stops the run before
either post is created. The runner never truncates tables or records a migration history.

## Run seeders in order

To group steps, inject `Fyre\DB\Seed\SeederRunner` into another seeder and call `run()` for
each step. This example assumes you have defined `CountriesSeeder` and `DemoSeeder`.

```php
public function __construct(
    protected SeederRunner $seeders
) {}

#[Override]
public function run(): void
{
    $this->seeders->run('Countries');
    $this->seeders->run('Demo');
}
```

You can also run a seeder directly with `app(SeederRunner::class)->run('Demo')`. Each call
builds a fresh seeder. Calling a seeder that is already running on the same runner raises an error.

## Make reference data repeatable

For a `countries` table with a unique `code` column, inject `Fyre\DB\ConnectionManager` as
`$this->connections` and use an [upsert](queries.md#upsert-queries) in `CountriesSeeder::run()`.

```php
$this->connections->use()
    ->upsert('code')
    ->into('countries')
    ->values([
        ['code' => 'AU', 'name' => 'Australia'],
        ['code' => 'NZ', 'name' => 'New Zealand'],
    ])
    ->execute();
```

Rerunning this step updates the names for existing codes. A direct database query bypasses
ORM validation and events. Use a factory or model when those checks are required.

## Discovery and failure handling

- The [engine](../core/engine.md) registers a shared `SeederRunner` with `App\Seeders`. Use
  `addNamespace()` to append another namespace. The first matching `Seeder` subclass wins.
- Use `make:seeder Examples.Demo` and `db:seed Examples.Demo` for a nested namespace. The generator
  defaults to the first registered namespace. Specifying `--namespace` changes the destination only.
- Throw on failure or use [`saveOrFail()`](../orm/saving.md#throwing-on-failure). The runner wraps
  failures in `Fyre\DB\Exceptions\DbException` with the original exception as the previous exception.
  The command reports the failing seeder on stderr and returns exit code `1`.
- Earlier writes can remain committed if a later step fails. To make several writes atomic, wrap
  them in [a transaction](connections.md#transactions) on the connection they share.
