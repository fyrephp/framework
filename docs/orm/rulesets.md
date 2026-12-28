# Rule Sets

Use rule sets when you need save-time integrity checks such as uniqueness or foreign-key existence.

Rule sets are for model and database integrity, not for validating raw user input.

## Table of Contents

- [Start here](#start-here)
- [Where rule sets run](#where-rule-sets-run)
- [Defining rules](#defining-rules)
  - [Building rules in a model](#building-rules-in-a-model)
  - [Adding custom rules](#adding-custom-rules)
  - [Using container-injected dependencies](#using-container-injected-dependencies)
  - [Writing a batch rule](#writing-a-batch-rule)
- [Built-in rules](#built-in-rules)
  - [`RuleSet::isUnique()`](#rulesetisunique)
  - [`RuleSet::existsIn()`](#rulesetexistsin)
  - [`RuleSet::isClean()`](#rulesetisclean)
- [Error messages and language keys](#error-messages-and-language-keys)
- [Related](#related)

## Start here

Use rule sets when you want to:

- check constraints that depend on existing database state
- attach save errors to an entity
- block a save when a model-level rule fails

Rule sets are distinct from validation:

- **Validation** (`Validator` / `Rule`) checks user input shape and per-field constraints (length, formats, required fields).
- **Rule sets** (`RuleSet`) check integrity in the context of the model and database.

## Where rule sets run

Rules run during `Model::save()` and `Model::saveMany()` when `$checkRules` is enabled (the default).

At a high level, the workflow looks like this:

1. Existing entities with no changes are skipped.
2. For new or dirty entities, existing errors prevent the save before rules run.
3. If rule checks are enabled, the model runs its `RuleSet` against the entity.
4. If any rule fails, the save fails.

`RuleSet::validate()` runs every registered rule rather than stopping at the first failure, and returns `true` only when all rules pass.

When ORM events are enabled, `ORM.beforeRules` runs before the rule set. `ORM.afterRules` runs only after every rule succeeds.

## Defining rules

### Building rules in a model

Override `Model::buildRules(RuleSet $rules): RuleSet` in your model to register the rules you want. The model builds the `RuleSet` the first time it needs it.

```php
namespace App\Models;

use Fyre\ORM\Model;
use Fyre\ORM\RuleSet;
use Override;

class UsersModel extends Model
{
    #[Override]
    public function buildRules(RuleSet $rules): RuleSet
    {
        return $rules
            ->add(RuleSet::isUnique(['email']))
            ->add(RuleSet::existsIn(['role_id'], 'Roles'));
    }
}
```

### Adding custom rules

`RuleSet::add(BatchRuleInterface|Closure $rule): static` accepts custom closures and rules that implement `Fyre\ORM\Rules\BatchRuleInterface`.

Existing custom closures still work. During a [batched save](saving.md#batching-checks-and-writes), the ORM runs each closure once per entity before moving to the next rule. Keep the default save order if the closure needs to see earlier writes.

When upgrading from 3.0, you can keep calls such as `$rules->add(RuleSet::isUnique(['email']))`. Both `isUnique()` and `existsIn()` now return invokable objects. Pass the object directly to `add()` so the ORM can group its checks. If a helper accepts or returns only `Closure`, use `$rule(...)` to obtain a closure for individual checks.

A rule closure should return:

- `true` to pass
- `false` to fail (and typically attach errors to the entity)

Custom rules usually:

- read entity state
- attach one or more errors to the entity
- return `false` to block the save

```php
namespace App\Models;

use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\RuleSet;
use Override;

class UsersModel extends Model
{
    #[Override]
    public function buildRules(RuleSet $rules): RuleSet
    {
        return $rules->add(static function(Entity $entity): bool {
            $email = (string) $entity->get('email');

            if ($email === '') {
                return true;
            }

            if (!str_ends_with($email, '@example.com')) {
                $entity->setError('email', 'invalid');

                return false;
            }

            return true;
        });
    }
}
```

### Using container-injected dependencies

Rule closures are executed via the container. The ORM provides `entity` and `model` arguments, and the container can resolve additional dependencies by type (for example `Lang`).

```php
namespace App\Models;

use Fyre\Core\Lang;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\RuleSet;
use Override;

class UsersModel extends Model
{
    #[Override]
    public function buildRules(RuleSet $rules): RuleSet
    {
        return $rules->add(static function(Entity $entity, Model $model, Lang $lang): bool {
            if (!$entity->isNew()) {
                return true;
            }

            if ($entity->hasValue('created_by')) {
                return true;
            }

            $message = $lang->get('RuleSet.isClean', ['fields' => 'created_by']) ?? $model->getAlias().' requires a creator';
            $entity->setError('created_by', $message);

            return false;
        });
    }
}
```

### Writing a batch rule

Implement `BatchRuleInterface` when one lookup can check several entities. For example, this rule checks that each post's integer `author_id` belongs to an author who can publish. It assumes the authors and posts share a database connection.

```php
namespace App\Rules;

use Fyre\Core\Lang;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Rules\BatchRuleInterface;
use Override;

class CanPublish implements BatchRuleInterface
{
    #[Override]
    public function __invoke(Entity $entity, Model $model, Lang $lang): bool
    {
        return $this->validateMany([$entity], $model, $lang) === [];
    }

    #[Override]
    public function batchSize(array $entities): int
    {
        return 100;
    }

    #[Override]
    public function validateMany(array $entities, Model $model, Lang $lang): array
    {
        $ids = array_map(static fn(Entity $post): int => $post->get('author_id'), $entities);

        $rows = $model->getConnection()
            ->select('id')
            ->from('authors')
            ->where(['id IN' => $ids, 'can_publish' => true])
            ->execute()
            ->all();

        $authors = array_column($rows, null, 'id');
        $failed = [];

        foreach ($entities as $i => $post) {
            if (isset($authors[$ids[$i]])) {
                continue;
            }

            $post->setError('author_id', 'This author cannot publish.');
            $failed[$i] = $post;
        }

        return $failed;
    }
}
```

Register the rule with `$rules->add(new CanPublish())` in `buildRules()` after importing `App\Rules\CanPublish`.

- `batchSize()` returns a positive maximum for the proposed group. The smallest limit across all rules and the requested save size wins. Return `1` when the entities must be saved in order.
- `__invoke()` checks a single entity, including a group of one. Return `false` on failure.
- `validateMany()` checks the group. Set errors on rejected entities and return them under their original input keys. Return `[]` on success. The ORM uses these keys to identify the first failed entity.

## Built-in rules

### `RuleSet::isUnique()`

Use `isUnique()` to enforce uniqueness across one or more fields.

```php
use Fyre\ORM\RuleSet;

$rules->add(RuleSet::isUnique(['email']));
```

Notes:

- New entities are checked on insert. On update, a plain rule skips the lookup when none of its fields are dirty. Changing any part of a composite key triggers a check that excludes the current row.
- A rule with a query callback still checks unchanged values because the callback may depend on other fields.
- If `$allowMultipleNulls` is `true`, any nullable `null` value in the checked fields makes the rule pass immediately.
- The check uses the write connection with ORM events disabled so it can see earlier writes in the same transaction.

Use `$callback` to further constrain the query, or `$message` to bypass language lookup for failures.

When [saving a batch](saving.md#batching-checks-and-writes) of new entities, the database checks stored rows and compares the supplied values within the batch. The first occurrence of a new value passes. Later duplicates fail in input order. Composite rules compare the full combination of fields. Keep a unique constraint on the database to protect against concurrent writes.

The ORM saves a group in order if an update changes a checked field, an insert omits a checked field or the rule uses a query callback. This lets each check see earlier writes, including values supplied by database defaults.

### `RuleSet::existsIn()`

Use `existsIn()` to ensure a set of local fields matches an existing record in a related model (commonly a `belongsTo` relationship).

```php
use Fyre\ORM\RuleSet;

$rules->add(RuleSet::existsIn(['role_id'], 'Roles'));
```

Notes:

- The relationship name must exist on the model (`$model->getRelationship($name)` must resolve).
- By default (`$allowNullableNulls === null`), the rule can pass immediately when **all** values are `null` and at least one of the involved columns is nullable.
- The check is performed against the target model using an ORM `find()` query with events disabled (`events: false`).
- For a `belongsTo` relationship, pass the foreign key fields in their configured order to check the corresponding binding key. For example, if `['tenant_id', 'order_code']` references `['tenant_id', 'code']`, the rule checks both columns in that order. Other fixed-target lookups default to the target model's primary key.
- Supply `$targetFields` to override the target columns or a query callback to further constrain the lookup.

Set `$allowNullableNulls` explicitly to override its schema-based default, or pass `$message` to bypass language lookup. A missing relationship throws an `OrmException`.

Batched checks support integer, string, UUID and composite keys. The database compares each reference using the target columns and returns the matching input positions. This preserves column collation rules even when the stored and supplied strings differ in case. Unchanged fields and allowed null values still skip the check.

The ORM checks each reference individually when the rule has a query callback or the relationship is polymorphic. Otherwise, references containing only scalar values or `null` can share a query. Each remaining reference gets its own lookup.

For a [polymorphic relationship](relationships.md#polymorphic-relationships), pass the foreign key columns to the rule and let the relationship supply its type field.

```php
$rules->add(RuleSet::existsIn(['subject_id'], 'Subject'));
```

Changing only `subject_type` from `post` to `video` checks the same ID against the video model. The lookup uses the mapped model's write connection and binding key by default. For a nullable relationship, clearing the type and its nullable key fields detaches the reference unless the rule requires a parent with `allowNullableNulls: false`.

### `RuleSet::isClean()`

Use `isClean()` to forbid changes to specific fields once an entity is persisted.

```php
use Fyre\ORM\RuleSet;

$rules->add(RuleSet::isClean(['email_verified_at']));
```

Notes:

- New entities always pass this rule.
- Only fields that are dirty are considered; unchanged fields pass immediately.

Pass `$message` when you do not want to use the configured language value.

All three built-in rules pass immediately when their field list is empty. `existsIn()` skips unchanged references, including the type field for polymorphic relationships.

## Error messages and language keys

When a built-in rule fails and no explicit message is passed, it falls back to a language key via `Lang`:

- `RuleSet.existsIn`
- `RuleSet.isUnique`
- `RuleSet.isClean`

If no language value is available, the rules fall back to `'invalid'`.

## Related

- [Entities](entities.md)
- [Models](models.md)
- [Saving Data](saving.md)
- [ORM Relationships](relationships.md)
- [Form Validators](../form/validators.md)
- [ORM Events](events.md)
