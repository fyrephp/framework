# ORM Relationships

Relationships describe how records in different models connect. Define them to load related data with `contain()`, filter across tables, save related entities, and cascade deletes.

## Table of Contents

- [Start here](#start-here)
- [Defining relationships](#defining-relationships)
  - [Using `initialize()` helpers](#using-initialize-helpers)
  - [Using model attributes](#using-model-attributes)
  - [Relationship names and entity properties](#relationship-names-and-entity-properties)
- [Relationship types](#relationship-types)
  - [`BelongsTo`](#belongsto)
  - [`HasOne`](#hasone)
  - [`HasMany`](#hasmany)
  - [`ManyToMany`](#manytomany)
- [Common relationship options](#common-relationship-options)
- [Composite relationship keys](#composite-relationship-keys)
  - [Many-to-many keys](#many-to-many-keys)
- [Loading related data with `contain()`](#loading-related-data-with-contain)
  - [Contain shapes](#contain-shapes)
  - [Contain options](#contain-options)
  - [Contain callbacks](#contain-callbacks)
- [Loading strategies](#loading-strategies)
  - [Join loading: `join`](#join-loading-join)
  - [Eager loading: `select`, `subquery`, `cte`](#eager-loading-select-subquery-cte)
- [Filtering with relationship joins](#filtering-with-relationship-joins)
  - [`leftJoinWith()` and `innerJoinWith()`](#leftjoinwith-and-innerjoinwith)
  - [`matching()`](#matching)
  - [`notMatching()`](#notmatching)
- [Cascading deletes and unlinking](#cascading-deletes-and-unlinking)
- [Behavior notes](#behavior-notes)
- [Related](#related)

## Start here

Define a relationship on the model you query (the source) and name the related model (the target). For example, if each user can write several posts, define `hasMany('Posts')` on `UsersModel`.

- [Load related records](finding.md) with `contain()` or filter results with `matching()`.
- [Save related records](saving.md) by passing nested data to the model.
- [Configure cascading deletes](deleting.md) to remove dependent records.

## Defining relationships

### Using `initialize()` helpers

Define relationships in a model’s `initialize()` method using the relationship helpers:

```php
namespace App\Models;

use Fyre\ORM\Model;
use Override;

class UsersModel extends Model
{
    #[Override]
    public function initialize(): void
    {
        $this->hasOne('Addresses');
        $this->hasMany('Posts');
    }
}
```

### Using model attributes

You can also define relationships using model attributes. Attributes are loaded when the model is constructed, before `initialize()` runs, so you can mix both approaches.

```php
namespace App\Models;

use Fyre\ORM\Attributes\HasMany;
use Fyre\ORM\Attributes\HasOne;
use Fyre\ORM\Model;
use Override;

#[HasOne('Addresses')]
#[HasMany('Posts')]
class UsersModel extends Model
{
    #[Override]
    public function initialize(): void
    {
        $this->hasMany('Comments', [
            'dependent' => true,
        ]);
    }
}
```

### Relationship names and entity properties

Each relationship has:

- a **relationship name** (the alias you pass to `hasMany('Posts')`)
- a **property name** (where the related data is stored on the entity)

By default, property names are derived from the relationship name:

- single-valued relationships (`belongsTo`, `hasOne`) use a singular underscored property (for example, `Addresses` → `address`)
- multi-valued relationships (`hasMany`, `manyToMany`) use a plural underscored property (for example, `Posts` → `posts`)

Override the property name with `propertyName`:

```php
namespace App\Models;

use Fyre\ORM\Model;
use Override;

class PostsModel extends Model
{
    #[Override]
    public function initialize(): void
    {
        $this->belongsTo('Users', [
            'propertyName' => 'author',
        ]);
    }
}
```

## Relationship types

### `BelongsTo`

Use `belongsTo()` when the **source** model stores the foreign key and the related record is a single entity.

- Default strategy: `join` (also supports `select`)
- Foreign key default: derived from the relationship name (for example, `Users` → `user_id`)
- Single-column binding key default: the target model’s first primary key column

Define it using `initialize()`:

```php
namespace App\Models;

use Fyre\ORM\Model;
use Override;

class PostsModel extends Model
{
    #[Override]
    public function initialize(): void
    {
        $this->belongsTo('Users', [
            'foreignKey' => 'user_id',
        ]);
    }
}
```

Or define it using an attribute:

```php
use Fyre\ORM\Attributes\BelongsTo;
use Fyre\ORM\Model;

#[BelongsTo('Users', ['foreignKey' => 'user_id'])]
class PostsModel extends Model {}
```

### `HasOne`

Use `hasOne()` when the **target** model stores the foreign key and the related record is a single entity.

- Default strategy: `join` (also supports `select`)
- Foreign key default: derived from the source model alias (for example, `Users` → `user_id`)
- Single-column binding key default: the source model’s first primary key column

Define it using `initialize()`:

```php
namespace App\Models;

use Fyre\ORM\Model;
use Override;

class UsersModel extends Model
{
    #[Override]
    public function initialize(): void
    {
        $this->hasOne('Addresses', [
            'foreignKey' => 'user_id',
        ]);
    }
}
```

Or define it using an attribute:

```php
use Fyre\ORM\Attributes\HasOne;
use Fyre\ORM\Model;

#[HasOne('Addresses', ['foreignKey' => 'user_id'])]
class UsersModel extends Model {}
```

### `HasMany`

Use `hasMany()` when the **target** model stores the foreign key and the related records are a list of entities.

- Default strategy: `select` (also supports `subquery` and `cte`)
- Foreign key default: derived from the source model alias (for example, `Users` → `user_id`)
- Single-column binding key default: the source model’s first primary key column
- Save strategies: `append` (default) or `replace`

Define it using `initialize()`:

```php
namespace App\Models;

use Fyre\ORM\Model;
use Override;

class UsersModel extends Model
{
    #[Override]
    public function initialize(): void
    {
        $this->hasMany('Posts', [
            'foreignKey' => 'user_id',
            'saveStrategy' => 'replace',
            'sort' => 'Posts.id DESC',
        ]);
    }
}
```

Or define it using an attribute:

```php
use Fyre\ORM\Attributes\HasMany;
use Fyre\ORM\Model;

#[HasMany('Posts', ['saveStrategy' => 'replace'])]
class UsersModel extends Model {}
```

### `ManyToMany`

Use `manyToMany()` when the source and target are linked through a junction (link) model/table.

- Default strategy: `select` (also supports `subquery` and `cte`)
- Junction model default (`through`): derived from the source model class alias and relationship name
- Single-column target binding key default: the target model’s first primary key column; configure the junction’s `BelongsTo` relationship to reference another unique column
- When loaded, junction row data is attached to each related entity under `_joinData`
- Save strategies: `append` or `replace` (default)

Define it using `initialize()`:

```php
namespace App\Models;

use Fyre\ORM\Model;
use Override;

class PostsModel extends Model
{
    #[Override]
    public function initialize(): void
    {
        $this->manyToMany('Tags', [
            'through' => 'PostsTags',
            'foreignKey' => 'post_id',
            'targetForeignKey' => 'tag_id',
            'saveStrategy' => 'replace',
            'sort' => 'Tags.name ASC',
        ]);
    }
}
```

Or define it using an attribute:

```php
use Fyre\ORM\Attributes\ManyToMany;
use Fyre\ORM\Model;

#[ManyToMany('Tags', ['through' => 'PostsTags'])]
class PostsModel extends Model {}
```

To reference a non-primary target column, configure a `BelongsTo` relationship on the junction model using the same relationship name. For example, when `posts_tags.tag_code` references `tags.code`:

```php
// PostsModel::initialize()
$this->manyToMany('Tags', [
    'through' => 'PostsTags',
    'targetForeignKey' => 'tag_code',
]);

// PostsTagsModel::initialize()
$this->belongsTo('Tags', [
    'foreignKey' => 'tag_code',
    'bindingKey' => 'code',
]);
```

The many-to-many relationship reuses this junction relationship. Its type must be `BelongsTo`, and its foreign key and target model must match the many-to-many configuration.

## Common relationship options

All relationship types support these common options:

- `classAlias`: Map the relationship name to a different model class alias.
- `propertyName`: Override the entity property name used to store related data.
- `foreignKey`: The column or ordered list of columns referencing the related record.
- `bindingKey`: The column or ordered list of columns referenced by the foreign key.
- `strategy`: Set the default loading strategy for this relationship.
- `joinType`: Set the default join type used when building joins (defaults to `LEFT`).
- `conditions`: Add default conditions applied when joining or loading this relationship.
- `dependent`: When unlinking, delete related rows instead of nulling out the foreign key (when possible).

Some relationship types add additional options:

- `HasMany`: `saveStrategy` (`append` or `replace`), `sort`
- `ManyToMany`: `through`, `targetForeignKey`, `saveStrategy` (`append` or `replace`), `sort`

## Composite relationship keys

When order IDs are unique within a tenant, match each order item using both the tenant and the order ID. For example, `orders` has a primary key of `(tenant_id, id)` and `order_items` references it with `(tenant_id, order_id)`.

```php
// OrdersModel::initialize()
$this->hasMany('OrderItems', [
    'foreignKey' => ['tenant_id', 'order_id'],
]);

// OrderItemsModel::initialize()
$this->belongsTo('Orders', [
    'foreignKey' => ['tenant_id', 'order_id'],
    'bindingKey' => ['tenant_id', 'id'],
]);
```

Columns pair by position. Both lists must have the same length, with distinct, non-empty column names in each list. These options also work with relationship attributes and `hasOne()`.

When `foreignKey` is a list and you omit `bindingKey`, Fyre uses the full primary key in schema order. A string `foreignKey` retains the single-column default. Specify `bindingKey` explicitly to reference a different unique key.

```php
$order = $Orders->get([1, 42], contain: ['OrderItems']);
```

This loads only items for order 42 in tenant 1. Loading skips incomplete keys, per-parent limits apply to each complete key, and saving nested items copies both columns. The relationship scopes the association only. Apply the tenant filter separately to the parent query.

### Many-to-many keys

For products identified by `(tenant_id, id)`, use `targetForeignKey` to specify the product columns on the junction.

```php
$this->manyToMany('Products', [
    'through' => 'OrderItems',
    'foreignKey' => ['tenant_id', 'order_id'],
    'targetForeignKey' => ['tenant_id', 'product_id'],
]);
```

Only junction rows with a matching product count towards a per-order limit or offset.

Both sides supply `tenant_id`. If the values disagree, saving raises `InvalidArgumentException` and the transaction rolls back. To reference a different target key, configure `belongsTo('Products', ...)` on the junction with the same foreign key columns in the same order.

## Loading related data with `contain()`

Use `contain()` to load relationship data onto entities (see [Finding Data](finding.md)).

```php
$users = $Users->find()
    ->contain('Posts')
    ->toArray();

$posts = $users[0]->get('posts');
```

### Contain shapes

Contain accepts:

- dotted strings: `Posts.Comments`
- lists: `['Posts', 'Addresses']`
- nested arrays, where each relationship can have nested `contain`

```php
$users = $Users->find()
    ->contain([
        'Posts' => [
            'Comments' => [
                'Users',
            ],
        ],
    ])
    ->toArray();
```

### Contain options

For eager-loading strategies (`select`, `subquery`, `cte`), contain options are passed as named arguments to relationship loading:

- `fields`, `orderBy`, `groupBy`, `having`, `limit`, `offset`, `epilog`
- `conditions` (an array, `Closure`, `ConditionExpression`, or raw string)
- `contain` (nested relationships for the related query)
- `strategy` (override the loader strategy for this contain path)
- `autoFields` (control auto-field selection for the related query)
- `connectionType` (connection type for the related query)
- `callback` (a `Closure` that receives and returns a `SelectQuery`)

For `HasMany` and `ManyToMany` relationships, `limit` and its optional `offset` apply separately to each source entity. Use `orderBy` to determine which related rows are selected:

```php
$users = $Users->find()
    ->contain([
        'Posts' => [
            'orderBy' => [
                'Posts.id' => 'DESC',
            ],
            'limit' => 3,
        ],
    ])
    ->toArray();
```

Each user in this example receives up to three posts. When several source entities are loaded together, the ORM applies the limit with a window query. `DISTINCT` and `UNION` queries cannot use per-source limits.

```php
$users = $Users->find()
    ->contain([
        'Posts' => [
            'conditions' => ['Posts.published' => true],
            'orderBy' => 'Posts.id DESC',
            'contain' => [
                'Comments' => [
                    'orderBy' => 'Comments.id ASC',
                ],
            ],
        ],
    ])
    ->toArray();
```

For join loading (`strategy` = `join`), the allowed option set is intentionally smaller:

- `strategy` (must be `join`)
- `type` (join type, defaults to the relationship join type)
- `conditions` (additional conditions as an array, `Closure`, `ConditionExpression`, or raw string)
- `fields` (extra target fields to select)
- `autoFields` (whether to auto-select target schema columns)
- `contain` (nested contain)

If you need to adjust join-safe metadata dynamically for join loading, use the `ORM.buildJoin` event on the target model. Unlike eager-loading callbacks, this hook only exposes mutable join metadata (`type` and `conditions`). The `conditions` value is normalized to an array before the event is dispatched.

### Contain callbacks

Callbacks run against the related `SelectQuery` right before it executes:

```php
use Fyre\ORM\Queries\SelectQuery;

$users = $Users->find()
    ->contain([
        'Posts' => [
            'callback' => static fn(SelectQuery $query): SelectQuery => $query->where([
                'Posts.featured' => true,
            ]),
        ],
    ])
    ->toArray();
```

## Loading strategies

### Join loading: `join`

`join` expands the main query with relationship joins so related data is hydrated from the same result rows. It is the default strategy for `BelongsTo` and `HasOne`.

`join` is also available for filtering-only joins via query helpers (see [Filtering with relationship joins](#filtering-with-relationship-joins)).

### Eager loading: `select`, `subquery`, `cte`

Eager-loading strategies load related data using additional queries and then assign the results onto each entity’s relationship property.

Valid eager-loading strategies depend on relationship type:

- `HasMany` and `ManyToMany`: `select`, `subquery`, `cte`
- `BelongsTo` and `HasOne`: `select`

Set a default strategy on the relationship:

```php
namespace App\Models;

use Fyre\ORM\Model;
use Override;

class UsersModel extends Model
{
    #[Override]
    public function initialize(): void
    {
        $this->hasMany('Posts')
            ->setStrategy('subquery');
    }
}
```

Or override the strategy per contain path:

```php
$users = $Users->find()
    ->contain([
        'Posts' => [
            'strategy' => 'cte',
        ],
    ])
    ->toArray();
```

## Filtering with relationship joins

When you need join semantics for filtering (and don’t necessarily want relationship properties hydrated), use the relationship-aware join helpers on `SelectQuery`.

### `leftJoinWith()` and `innerJoinWith()`

Use these to add relationship joins to the query.

The optional conditions argument accepts an array, `Closure`, `ConditionExpression`, or raw string.

```php
use Fyre\DB\Expressions\ConditionExpression;
use Fyre\DB\Query;

$query = $Users->find()
    ->leftJoinWith(
        'Posts',
        static fn(Query $query): ConditionExpression => $query->expr()
            ->eq('Posts.published', true)
    );
```

See [Query expressions](../database/expressions.md) for the available condition methods.

### `matching()`

`matching()` behaves like an `INNER` join and also hydrates matching rows into `_matchingData` on the entity.

```php
$users = $Users->find()
    ->matching('Posts', ['Posts.published' => true])
    ->toArray();

$matching = $users[0]->get('_matchingData');
```

### `notMatching()`

`notMatching()` excludes rows that have matching related records by adding a `NOT EXISTS (...)` subquery.

```php
$users = $Users->find()
    ->notMatching('Posts', ['Posts.published' => true])
    ->toArray();
```

For nested resource binding that scopes a child entity lookup through a parent relationship, see [Route Bindings](../routing/route-bindings.md).

## Cascading deletes and unlinking

When you delete an entity with cascading enabled (`delete($entity, $cascade = true, ...)`), the ORM will attempt to unlink rows through owning-side relationships (for example `hasOne`, `hasMany`, `manyToMany`).

For `HasOne` and `HasMany`, unlinking deletes related rows if the relationship is `dependent` or all foreign key columns are required. Otherwise, it sets only the nullable foreign key columns to `null`. For example, a required `tenant_id` stays in place when a nullable `order_id` is cleared.

For `ManyToMany`, unlinking removes rows from the junction model/table; it does not delete the target entities.

## Behavior notes

- Invalid relationship names in `contain()` throw an ORM exception during normalization.
- Relationship properties cannot conflict with real table columns; use `propertyName` to avoid collisions.
- When `strategy` is `join`, only join-safe contain options are allowed (for example, `orderBy`, `limit`, and `callback` are rejected).
- Calling `contain()` multiple times merges contain trees; if both contain calls include a `callback`, they are composed (the earlier callback runs first).
- `matching()` hydrates matching rows into `_matchingData`; `ManyToMany` attaches junction row data to each related entity under `_joinData`.

## Related

- [Models](models.md)
- [Entities](entities.md)
- [Finding Data](finding.md)
- [Saving Data](saving.md)
- [Deleting Data](deleting.md)
- [Query expressions](../database/expressions.md)
