# ORM Traits

Share behavior across models with traits. Fyre includes traits for soft deletes, automatic timestamps and tree traversal. You can also write your own to share methods or event handlers.

## Table of Contents

- [Start here](#start-here)
- [`SoftDeleteTrait`](#softdeletetrait)
  - [Soft delete behavior](#soft-delete-behavior)
  - [Query helpers](#query-helpers)
  - [Delete vs purge](#delete-vs-purge)
  - [Restore](#restore)
  - [Configuration](#configuration)
- [`TimestampsTrait`](#timestampstrait)
  - [When timestamps are set](#when-timestamps-are-set)
  - [Timestamp configuration](#timestamp-configuration)
- [`TreeTrait`](#treetrait)
  - [Find nodes](#find-nodes)
  - [Move a branch](#move-a-branch)
- [Custom traits](#custom-traits)
- [Related](#related)

## Start here

Choose the behavior your model needs.

- `SoftDeleteTrait` for deleted-at style records and restore or purge helpers
- `TimestampsTrait` for automatic created and modified fields
- `TreeTrait` for parent and child hierarchies

See [Models](models.md) for model resolution and configuration.

## `SoftDeleteTrait`

`SoftDeleteTrait` turns deletes into timestamp updates and filters deleted rows from normal queries.

### Soft delete behavior

Soft deletes do not remove rows. Instead, the trait sets a configured deleted field to the current timestamp and saves the entity.

Normal `find()` queries exclude deleted rows unless you opt in to include them.

The trait implements this through a `BeforeDelete` listener and registers rollback cleanup when setting the deleted field. Calling `delete(..., events: false)` bypasses the listener and permanently deletes the row.

### Query helpers

The trait adds helpers that change that default:

- `findWithDeleted(...)` — returns all records, including soft-deleted ones.
- `findOnlyDeleted(...)` — returns only soft-deleted records.

Both methods are wrappers around `Model::find(..., deleted: true)`.

They accept the same query arguments as `Model::find()`, including `conditions` and `having` callbacks.

The default exclusion is applied by a `BeforeFind` listener. Queries built with `events: false` bypass it; use the helpers when you intentionally need deleted rows.

```php
use Fyre\ORM\Model;
use Fyre\ORM\Traits\SoftDeleteTrait;

class UsersModel extends Model
{
    use SoftDeleteTrait;
}
```

When using a model that has the trait enabled, you can use the helpers (assume `$Users` is your model instance):

```php
// Default: excludes deleted rows.
$active = $Users->find()->toArray();

// Includes deleted rows.
$withDeleted = $Users->findWithDeleted()->toArray();

// Only deleted rows.
$deleted = $Users->findOnlyDeleted()->toArray();
```

### Delete vs purge

When the trait is enabled, calling `Model::delete($entity)` performs a soft delete unless you explicitly purge:

- `delete($entity, ..., purge: false)` → soft delete (default)
- `purge($entity, ...)` → hard delete (permanent)

The trait implements `purge()` and `purgeMany()` as wrappers around `delete()` / `deleteMany()` with `purge: true`.

Both purge methods accept the same `cascade` and `events` options as their corresponding delete methods.

When cascading soft deletes, dependent `hasOne`/`hasMany` relationships that also use `SoftDeleteTrait` are unlinked before the delete completes.

### Restore

The trait adds:

- `restore($entity, ...)`
- `restoreMany($entities, ...)`

Restore clears the deleted field (sets it to `null`) and saves. When restoring dependents, it:

- finds dependent `hasOne`/`hasMany` children that are deleted, and
- restores them in the same transaction (only when the target model also uses `SoftDeleteTrait`).

`restore()` and `restoreMany()` accept the normal save options (`saveRelated`, `checkRules`, `checkExists`, `events`, and `clean`) plus `dependents`. All default to `true`.

```php
$user = $Users->findOnlyDeleted()->first();
if ($user) {
    $Users->restore($user);
}
```

If restoring an entity or one of its dependents fails, the transaction is rolled back.

### Configuration

Set these properties in your model's `initialize()` method to change column names:

- `$deletedField` (default: `'deleted'`)

```php
namespace App\Models;

use Fyre\ORM\Model;
use Fyre\ORM\Traits\SoftDeleteTrait;
use Override;

class PostsModel extends Model
{
    use SoftDeleteTrait;

    #[Override]
    public function initialize(): void
    {
        $this->deletedField = 'deleted_at';
    }
}
```

## `TimestampsTrait`

### When timestamps are set

When a save proceeds to persistence, the trait sets timestamps to `DateTime::now()`:

- If the entity is new and the schema has the `$createdField` column, it sets that field.
- If the schema has the `$modifiedField` column, it sets that field.

Both fields are set through `Model::setTemporaryField()` right before persistence, so rolling back the transaction or savepoint restores their previous values.

Saving an existing entity with no dirty fields returns before the `BeforeSave` event, so its timestamps are not changed.

Timestamping is implemented by that event listener, so `save(..., events: false)` bypasses it.

### Timestamp configuration

Set these properties in your model's `initialize()` method to change column names:

- `$createdField` (default: `'created'`)
- `$modifiedField` (default: `'modified'`)

```php
namespace App\Models;

use Fyre\ORM\Model;
use Fyre\ORM\Traits\TimestampsTrait;
use Override;

class UsersModel extends Model
{
    use TimestampsTrait;

    #[Override]
    public function initialize(): void
    {
        $this->createdField = 'created_at';
        $this->modifiedField = 'updated_at';
    }
}
```

## `TreeTrait`

Use `TreeTrait` for categories, folders or other records where each node has at most one parent. Give the table a single integer or string primary key and a nullable `parent_id` column of the same type. A root has a null parent. Index the parent column for descendant queries.

```php
namespace App\Models;

use Fyre\ORM\Model;
use Fyre\ORM\Traits\TreeTrait;

class CategoriesModel extends Model
{
    use TreeTrait;
}
```

For a different parent column, set `$this->parentField` in `initialize()`. The trait reads the primary key from the model.

### Find nodes

Each finder returns a [select query](finding.md) and accepts the same query parameters as `Model::find()`. Call `findChildren()` without an ID to get the roots.

```php
$roots = $Categories->findChildren(orderBy: 'name')->all();
$children = $Categories->findChildren(12, orderBy: 'name')->all();

$ancestors = $Categories->findAncestors(12)->all();
$descendants = $Categories->findDescendants(12)->all();
```

Ancestor and descendant queries follow the links in one recursive SQL statement. Both exclude the starting node by default. Pass `includeSelf: true` to include it. A missing starting node returns no rows.

Results are flat and have no implied order. To build a nested branch for display, order the siblings by name and use [`nest()`](../utilities/collections.md#nested-structures) on copies of the rows. This keeps the original entities clean.

```php
use Fyre\ORM\Entity;

$branch = $Categories->findDescendants(12, includeSelf: true, orderBy: 'name')
    ->all()
    ->map(static fn(Entity $category): array => $category->toArray())
    ->nest()
    ->toList();
```

Query conditions filter the returned rows. Model `BeforeFind` listeners also apply at each step of the traversal. With `SoftDeleteTrait`, a deleted node stops traversal along that branch. Pass `deleted: true` to follow links through deleted nodes.

### Move a branch

Change the parent on the node at the top of the branch and save it. Its descendants keep their existing links. Set the parent to `null` to make the node a root.

```php
$category = $Categories->get(12);

if ($category) {
    $category->set('parent_id', 5);
    $Categories->saveOrFail($category);
}
```

An `AfterSave` listener checks that a changed parent chain reaches a root before the transaction commits. A missing parent or a cycle causes the save to roll back and adds an error to the parent field. A database foreign key may reject a missing parent before the listener runs.

The check follows stored links, including soft-deleted rows. Apply any rules about which parents users may choose in the application. Serialize concurrent moves that could affect the same branch, as each transaction can only check the links it sees.

Bulk updates, direct SQL and `save(..., events: false)` bypass the check. Choose how to handle children on deletion with a foreign key or an explicit [relationship](relationships.md).

## Custom traits

You can write your own PHP traits and apply them to models to share reusable logic. This is especially useful for ORM event listeners, since trait methods can use the same event attributes as methods defined directly on the model.

For example, you can bundle a `#[BeforeSave]` listener into a trait:

```php
use Fyre\Event\Event;
use Fyre\ORM\Entity;
use Fyre\ORM\Events\BeforeSave;

trait AuditTrait
{
    #[BeforeSave]
    public function setAuditFields(Event $event, Entity $entity, array $options): void
    {
        $entity->set('modified_by', 123);
    }
}
```

Then apply it to a model:

```php
use Fyre\ORM\Model;

class UsersModel extends Model
{
    use AuditTrait;
}
```

## Related

- [Models](models.md)
- [Finding Data](finding.md)
- [ORM Events](events.md)
- [Saving Data](saving.md)
- [Deleting Data](deleting.md)
