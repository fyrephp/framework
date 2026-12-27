# Entity Factories

Define reusable input for an ORM model, then build an unsaved entity or persist it. The same factory
can supply data to a [seeder](../database/seeders.md) and a test.

## Table of Contents

- [Define a factory](#define-a-factory)
- [Build and save entities](#build-and-save-entities)
- [Include related records](#include-related-records)
- [Use factories in tests](#use-factories-in-tests)

## Define a factory

Run `./bin/fyre make:factory Posts` to generate `app/Factories/PostsFactory.php`. The generator
creates an empty definition without reading a database. Set the fields your model expects.

The generator uses `EntityLocator` to determine the entity type. When `Posts` maps to
`App\Entities\Post`, the generated `@extends Factory<Post>` annotation lets PHPStan infer
`Post` for `make()` and `create()`, and `Post[]` for the batch methods. If you generate
the factory before the entity exists, the annotation uses the default entity class. Update the
import and annotation when you add the entity.

```php
<?php
declare(strict_types=1);

namespace App\Factories;

use App\Entities\Post;
use Fyre\ORM\Factory;
use Override;

/**
 * @extends Factory<Post>
 */
class PostsFactory extends Factory
{
    public function published(): static
    {
        return $this->state(['content' => 'Published']);
    }

    #[Override]
    protected function definition(): array
    {
        return [
            'title' => 'Example post',
            'content' => 'Draft',
        ];
    }
}
```

The factory resolves the `Posts` model by removing `Factory` from its short class name.
To target a different model, declare `#[Override] protected string $classAlias = 'Posts';`
on the subclass. Use the model alias even when the entity class name is singular.

## Build and save entities

Inject `App\Factories\PostsFactory` into a constructor or resolve it through the container.

```php
use App\Factories\PostsFactory;

$posts = app(PostsFactory::class);
$draft = $posts->make();
$post = $posts->published()->create(['title' => 'First post']);
```

The draft has the title `Example post` and content `Draft`. The saved post has the title
`First post` and content `Published`. The `published()` method is a named state defined by
the application. It calls `state()`, which returns a copy and leaves the original factory unchanged.

The factory calls `definition()` for each record, including each item in a batch. Fields are merged
at the top level. Later states override earlier ones, and call-specific overrides win. If a field
must be unique, generate a distinct value in `definition()` or supply a different value per call.

| Method | Behavior |
| --- | --- |
| `data($overrides = [])` | Merge the input and expand allowed nested factories into arrays before parsing or validation. |
| `associated()` | Return the relationships the model will build from the input. |
| `make($overrides = [])` | Call `newEntity()` with normal guards, parsing and validation. Inspect `getErrors()` on the result. |
| `makeMany($count, $overrides = [])` | Build a list of unsaved entities with a fresh definition for each. |
| `create($overrides = [])` | Build an entity, call `saveOrFail()` and return the saved entity. |
| `createMany($count, $overrides = [])` | Save the batch with `saveManyOrFail()` and return the saved entities. |

Both batch methods accept zero and reject negative counts. The create methods preserve application
rules and [normal save behavior](saving.md#throwing-on-failure). A failed batch rolls back the
batch's writes. Both methods throw `Fyre\ORM\Exceptions\PersistenceFailedException` when the
model rejects a save. Call `getEntity()` on the exception to inspect the rejected entity.

## Include related records

Use the relationship property name as the field key. For a post that belongs to a user,
pass a `UsersFactory` instance or an array of user fields. This example uses the same
factories as the [demo seeder](../database/seeders.md#create-demo-data).

```php
use App\Factories\UsersFactory;

$users = app(UsersFactory::class);
$input = ['user' => $users];
$preview = $posts->make($input);
$saved = $posts->create($input);
```

`make()` builds the related entity without saving either record. `create()` uses the ORM's
[related save workflow](saving.md#saving-related-entities). Keep definitions free of writes.
Calling `create()` inside `definition()` would persist data even when building a preview.

Factories use the model's default of `null` for `$associated`, which allows direct relationships.
Use `[]` to ignore relationship arrays or specify relationship aliases to select paths. For example,
to build a user with posts and their comments, add this property to `UsersFactory`.

```php
#[Override]
protected array|string|null $associated = 'Posts.Comments';
```

Pass a list of rows for a to-many relationship. The outer factory controls which relationships
the ORM builds and validates. It skips factory definitions on excluded paths.

```php
$post = $posts->published()->state([
    'comments' => [
        ['content' => 'First comment'],
    ],
]);

$author = $users->create([
    'posts' => [$post],
]);
```

Pass factory instances directly to defer evaluation until the relationship is selected.
Calling `$post->data()` yourself evaluates the definition immediately.

For a [polymorphic relationship](relationships.md#polymorphic-relationships), pass the parent
factory directly. Given a `Subject` relationship that maps `post` to `Posts`, the comment
factory can infer the type from the posts factory.

```php
$data = $comments->data(['subject' => $posts]);
$comment = $comments->make(['subject' => $posts]);
```

`data()` returns `subject_type` set to `post` and a nested `subject` array. `make()` builds
the parent entity through the model. In a nested collection, each row can use a different
parent factory. For a path such as `Subject.Owner`, the factory infers each type from the
parent factory at that level. An explicit type must agree with the parent factory.

A `type` callback receives the row with the parent factory expanded into an array. The callback can inspect the same fields whether you pass a factory or its data.

For ordinary input passed directly to `newEntity()`, specify the type in `associated`.

You can reuse a factory in sibling rows, such as `'posts' => [$post, $post]`. If a definition
refers back to a factory already being evaluated, the framework throws `Fyre\ORM\Exceptions\OrmException`.
Nesting also stops at 64 active factories to catch recursive definitions that create a fresh
instance on every call.

## Use factories in tests

Inside a [test case](../testing/test-case.md), resolve the same application factory.

```php
$posts = $this->app->use(PostsFactory::class);
$post = $posts->published()->make(['title' => 'Example']);

$this->assertTrue($post->isNew());
$this->assertSame('Published', $post->get('content'));
```

Building entities can read schema metadata. Configure [test connections](../testing/configuration.md)
before resolving models. Direct factory writes use the model's usual connection. For automatic
setup and cleanup, [use the factory in a fixture](../testing/fixtures.md#use-factories-in-fixtures).
