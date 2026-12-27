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
- [Polymorphic relationships](#polymorphic-relationships)
  - [Loading different parent types](#loading-different-parent-types)
  - [Saving a polymorphic reference](#saving-a-polymorphic-reference)
  - [Sharing a junction table](#sharing-a-junction-table)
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

## Polymorphic relationships

Use `MorphTo` when a row can belong to one of several models. For example, a comment on a post stores `post` in `subject_type` and the post ID in `subject_id`. A video can have the same ID. Index the two columns together.

```php
namespace App\Models;

use Fyre\ORM\Attributes\MorphMany;
use Fyre\ORM\Attributes\MorphTo;
use Fyre\ORM\Model;

#[MorphTo('Subject', [
    'types' => [
        'post' => 'Posts',
        'video' => 'Videos',
    ],
])]
class CommentsModel extends Model {}

#[MorphMany('Comments', ['inverse' => 'Subject', 'dependent' => true])]
class PostsModel extends Model {}

#[MorphMany('Comments', ['inverse' => 'Subject', 'dependent' => true])]
class VideosModel extends Model {}
```

The `types` map pairs unique lowercase tokens with model class aliases. Keep the stored tokens stable when renaming models. The `inverse` option names the `MorphTo` declaration on the child. The ORM uses that declaration to derive the type and keys for reads, writes and [unlinking](#cascading-deletes-and-unlinking).

For a single child, use `morphOne('Avatars', ['inverse' => 'Owner'])` and declare `Owner` on the avatars model. A unique index on `(owner_type, owner_id)` enforces one avatar per owner.

Each attribute has an equivalent `initialize()` helper. Override `typeField` to rename the type column. Use [composite keys](#composite-relationship-keys) when IDs repeat across tenants.

```php
// CommentsModel::initialize()
$this->morphTo('Subject', [
    'types' => ['post' => 'Posts', 'video' => 'Videos'],
    'foreignKey' => ['tenant_id', 'subject_id'],
    'bindingKey' => ['tenant_id', 'id'],
]);

// PostsModel::initialize()
$this->morphMany('Comments', ['inverse' => 'Subject']);
```

By default, `MorphTo` uses each target’s full primary key. Its columns must match the foreign key in number, order and type. For optional references, allow both the type and the subject ID to be null. Required columns such as `tenant_id` remain set when clearing the reference.

### Loading different parent types

```php
$comments = $Comments->find(contain: 'Subject')->all();
$post = $Posts->get(42, contain: 'Comments');
```

`MorphTo` uses the `select` strategy and runs one additional query per type present in the buffered result. When [streaming results](finding.md#buffering-vs-streaming), it runs one query per type in each chunk. The default chunk size is one parent.

Missing or filtered targets yield `null` without clearing the stored keys. Unknown tokens raise an ORM exception.

Use `byType` inside `contain` to configure each parent query. Shared paths such as `Subject.Authors` must exist on every target.

You can pass the same `byType` map directly to `findRelated()` and `loadRelated()`. Both methods apply each type’s [callback](#contain-callbacks) to its parent query.

```php
$comments = $Comments->find(contain: [
    'Subject' => [
        'byType' => [
            'post' => [
                'contain' => ['Authors'],
                'conditions' => ['Posts.published' => true],
            ],
            'video' => ['contain' => ['Channels']],
        ],
    ],
])->all();
```

The example keeps comments on unpublished posts and sets their `subject` to `null`. To filter comments themselves, use `hasMorph()`. Each branch checks whether a matching parent exists on the same connection.

```php
$query = $Comments->find();

$visible = $query->hasMorph('Subject', [
    'post' => ['Posts.published' => true],
    'video' => ['Videos.public' => true],
]);

$comments = $query->where($visible)->all();
```

Omitted types and missing parents fail the filter. Use `$query->expr()->not($visible)` to select the complement. Joins, `matching()` and `notMatching()` require a fixed target, such as `Posts → Comments`. To access one concrete model, call `$Comments->Subject->getTargetFor('post')`.

### Saving a polymorphic reference

Pass nested comments to a post or video through the usual [saving API](saving.md#saving-related-entities). The parent supplies the type and foreign key. To change a comment’s parent, assign the new parent entity directly.

```php
$comment->set('subject', $video);
$Comments->saveOrFail($comment);
```

For nested arrays, choose the type explicitly in `associated` so the ORM can select the correct model before parsing input.

```php
$comment = $Comments->newEntity([
    'content' => 'Thanks for the update.',
    'subject' => ['title' => 'Release notes'],
], associated: ['Subject' => ['type' => 'post']]);

$Comments->saveOrFail($comment);
```

Keep the type and key columns guarded against untrusted input. Authorize access to the parent separately. A single database foreign key cannot enforce a reference to several tables. For explicit key assignments, add `RuleSet::existsIn(['subject_id'], 'Subject')` to [check the mapped parent](rulesets.md). Include all foreign key columns for a composite reference.

### Sharing a junction table

Define the type map on the junction. Keep a foreign key to `tags` and a unique index on `(subject_type, subject_id, tag_id)`.

```php
// TaggingsModel::initialize()
$this->morphTo('Subject', [
    'types' => ['post' => 'Posts', 'video' => 'Videos'],
]);
$this->belongsTo('Tags');

// PostsModel::initialize() and VideosModel::initialize()
$this->morphToMany('Tags', [
    'through' => 'Taggings',
    'inverse' => 'Subject',
]);

// TagsModel::initialize()
$this->morphedByMany('Posts', [
    'through' => 'Taggings',
    'inverse' => 'Subject',
]);
$this->morphedByMany('Videos', [
    'through' => 'Taggings',
    'inverse' => 'Subject',
]);
```

Both relationships extend `ManyToMany` directly. `MorphToMany` takes the type from the source. `MorphedByMany` takes it from the target. Both support `_joinData` and the usual [many-to-many save strategies](#manytomany). Replacing a tag’s posts preserves its video links. To paginate both types together, query `Taggings` with `contain: 'Subject'`.

## Common relationship options

Relationships with a fixed target support these common options:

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

To group independent writes within a related collection, set `batchSize` on the relationship.

```php
$this->hasMany('Posts', ['batchSize' => 100]);
$this->manyToMany('Tags', ['batchSize' => 50]);
```

Each parent saves its own collection. For `ManyToMany`, the size applies to both the related records and the junction rows. Unlinking uses the same size for dependent deletes or updates to nullable foreign keys. The [batching rules for saves](saving.md#batching-checks-and-writes) also apply here. A size passed to the parent’s `saveMany()` or `deleteMany()` only affects the parents.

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

When matching related rows in memory, the ORM treats an integer and its string representation as the same key. For example, `[1, 42]` matches `['1', '42']`. Leading zeros remain significant, so `'042'` is distinct from `42`. The same comparison applies to [primary key existence checks](saving.md#saving-many-entities).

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
