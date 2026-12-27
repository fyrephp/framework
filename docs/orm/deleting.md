# Deleting Data

Delete an entity to run lifecycle events, apply relationship rules, or use soft deletes. For a bulk delete by condition, use `deleteAll()`.

## Table of Contents

- [Start here](#start-here)
- [Deleting entities](#deleting-entities)
  - [`delete()`](#delete)
  - [`deleteMany()`](#deletemany)
  - [Throwing on failure](#throwing-on-failure)
- [Cascading into relationships](#cascading-into-relationships)
- [Bulk deletes with `deleteAll()`](#bulk-deletes-with-deleteall)
- [Soft deletes with `SoftDeleteTrait`](#soft-deletes-with-softdeletetrait)
- [Delete events](#delete-events)
- [Behavior notes](#behavior-notes)
- [Related](#related)

## Start here

Choose the delete style based on what you need:

- use `delete()` or `deleteMany()` when callbacks, cascades, or traits should run
- use `deleteAll()` when you want a direct table delete
- use `SoftDeleteTrait` when deletes should mark rows instead of removing them

Most examples on this page assume you already have a model instance such as `$Users`.

## Deleting entities

### `delete()`

`delete(Entity $entity, bool $cascade = true, bool $events = true, ...$options): bool` deletes a single entity.

If `$cascade` is enabled, the delete can cascade into owning-side relationships (see [Cascading into relationships](#cascading-into-relationships)).

When `$events` is enabled, the model dispatches `ORM.beforeDelete` and `ORM.afterDelete` during the transaction, and `ORM.afterDeleteCommit` after the transaction commits (see [ORM Events](events.md)).

```php
$user = $Users->get(10);
if ($user) {
    $Users->delete($user, cascade: true);
}
```

### `deleteMany()`

`deleteMany(iterable $entities, bool $cascade = true, bool $events = true, int|null $batchSize = null, ...$options): bool` deletes multiple entities in a single transaction.

If the iterable is empty, `deleteMany()` returns `true`. If any entity delete returns `false` (including cascades), the transaction is rolled back and the method returns `false`.

```php
$entities = $Users->find()
    ->where(['Users.active' => 0])
    ->all();

$Users->deleteMany($entities);
```

#### Batching independent deletes

Pass `batchSize` to `deleteMany()` or `deleteManyOrFail()` when each deletion is independent. This example deletes expired sessions in groups of up to 250 while still running their callbacks.

```php
$sessions = $Sessions->find(conditions: ['Sessions.expires <' => '2025-01-01'])->all();

$Sessions->deleteManyOrFail($sessions, batchSize: 250);
```

Within each group, the ORM runs `beforeDelete` in input order and deletes the rows. It runs `afterDelete` in input order only if every row in the group was deleted. A missing row skips `afterDelete` for the entire group, even for rows deleted by an earlier statement in that group.

All groups share one transaction. A cancellation stops dispatch immediately. A failure rolls back earlier writes, but callbacks from completed groups have already run. `afterDeleteCommit` waits for the outer transaction to commit.

If you override `deleteAll()`, the ORM deletes one entity at a time within the same transaction. If a custom `unlinkAll()` rejects a group of parents, `deleteManyOrFail()` reports the first parent submitted to that relationship.

PostgreSQL and SQLite 3.35+ can return deleted integer keys, including composite keys. MySQL and MariaDB lock the matching rows before deleting them together. PostgreSQL also uses a locking read for other key types. If the ORM cannot reliably match rows to inputs, it deletes them individually. A repeated key fails on its second occurrence. `deleteManyOrFail()` identifies the first failed entity in input order.

The ORM may reduce the group size to stay within parameter limits. For relationships bound to the parent's integer primary key, including composite keys, it loads the related rows once per relationship per group. It unlinks children in parent order before deleting the parents. Other binding keys use individual lookups. A child failure identifies the parent whose unlink failed.

[Soft deletes](#soft-deletes-with-softdeletetrait) run as individual saves inside the `beforeDelete` listener, so their own callbacks can run before another entity fails.

Omit `batchSize` or pass `null` or `1` when a listener or trigger depends on a preceding delete. Values below `1` throw `InvalidArgumentException`.

### Throwing on failure

`deleteOrFail()` and `deleteManyOrFail()` accept the same arguments as `delete()` and `deleteMany()`. They return `true` on success and throw `Fyre\ORM\Exceptions\PersistenceFailedException` when the corresponding method returns `false`.

The exception extends `OrmException`. Its `getEntity()` method returns the entity that failed, including the specific failed entity in a batch.

```php
$Users->deleteOrFail($user);
$Users->deleteManyOrFail($entities, cascade: false);
```

Cascades, events, soft deletes, and transaction rollback behave as they do for the original methods. Existing exceptions propagate unchanged. An empty iterable passed to `deleteManyOrFail()` succeeds.

## Cascading into relationships

When cascading is enabled (`cascade: true`), `delete()` / `deleteMany()` attempt to unlink related records for each owning-side relationship defined on the model (see [ORM Relationships](relationships.md)).

Related records are unlinked or deleted before the parent row, within the same transaction, so immediate foreign-key constraints remain satisfied.

For each relationship, the ORM calls `Relationship::unlinkAll()`:

- If the relationship is dependent or all foreign key columns are required, the target model deletes the related records with `deleteMany()`.
- Otherwise, unlinking sets only the nullable foreign key columns to `null` and saves the records. Required columns in a [composite key](relationships.md#composite-relationship-keys) keep their values.

## Bulk deletes with `deleteAll()`

`deleteAll(array|Closure|ConditionExpression|string $conditions): int` deletes all rows matching the conditions and returns the number of rows affected.

`deleteAll()` executes as a direct delete query, so it:

- does not require entities
- does not cascade into relationships
- does not dispatch `ORM.*Delete*` events

```php
$affected = $Sessions->deleteAll(['Sessions.expires <' => '2025-01-01']);
```

## Soft deletes with `SoftDeleteTrait`

Models that use `Fyre\ORM\Traits\SoftDeleteTrait` change what “delete” means: `delete()` / `deleteMany()` are intercepted by the trait’s `#[BeforeDelete]` listener and turned into a soft delete (the configured deleted field is set to the current timestamp and the entity is saved), unless `purge: true` is passed.

When soft deleting with cascading enabled, the trait unlinks dependent `HasOne` / `HasMany` relationships whose target models also use `SoftDeleteTrait`.

`SoftDeleteTrait` also provides `purge()` and `purgeMany()` convenience methods for permanent deletes.

## Delete events

To attach model methods to delete lifecycle events, use the ORM event attributes:

- `#[BeforeDelete]` for `ORM.beforeDelete`
- `#[AfterDelete]` for `ORM.afterDelete`
- `#[AfterDeleteCommit]` for `ORM.afterDeleteCommit`

For how attributes are discovered and what listener signatures receive, see [ORM Events](events.md).

```php
use Fyre\Event\Event;
use Fyre\ORM\Entity;
use Fyre\ORM\Events\BeforeDelete;
use Fyre\ORM\Model;

class UsersModel extends Model
{
    #[BeforeDelete]
    public function preventDeletes(Event $event, Entity $entity, array $options): void
    {
        $event->setResult(false);
    }
}
```

## Behavior notes

- `delete()` and `deleteMany()` always run inside a transaction, so cascade failures roll back the whole delete.
- Exceptions raised during deletion or commit roll back the transaction and propagate to the caller; they are not converted to `false`.
- Entity deletes return `false` when no rows are affected.
- Changing primary key values on an existing entity throws an `OrmException` when deleted.
- `ORM.afterDeleteCommit` is dispatched after the transaction commits (and `deleteMany()` dispatches it once per entity when enabled).

## Related

- [ORM Relationships](relationships.md)
- [ORM Events](events.md)
- [Saving Data](saving.md)
- [Finding Data](finding.md)
- [Database queries](../database/queries.md)
