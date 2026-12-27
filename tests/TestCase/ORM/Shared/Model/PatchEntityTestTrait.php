<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use Tests\Mock\Entities\Address;
use Tests\Mock\Entities\Post;
use Tests\Mock\Entities\Tag;

trait PatchEntityTestTrait
{
    public function testPatchEntitiesMissingData(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $Items->patchEntities($items, [
            [
                'name' => 'Updated',
            ],
        ]);

        $this->assertArraysAreIdentical(
            ['Updated', 'Test 2'],
            [$items[0]->name, $items[1]->name]
        );
    }

    public function testPatchEntity(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEmptyEntity();

        $Items->patchEntity($item, [
            'name' => 'Test',
        ]);

        $this->assertSame(
            'Test',
            $item->get('name')
        );

        $this->assertTrue(
            $item->isDirty()
        );
    }

    public function testPatchEntityAccessible(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEmptyEntity();

        $Items->patchEntity($item, [
            'name' => 'Test',
        ], accessible: [
            'name' => false,
        ]);

        $this->assertNull(
            $item->get('name')
        );

        $this->assertArraysAreIdentical(
            [
                '*' => true,
            ],
            $item->getAccessible(),
        );
    }

    public function testPatchEntityAccessibleRevoke(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $item = $Items->newEmptyEntity();

        $item->setAccess('*', false);
        $item->setAccess('name', true);

        $Items->patchEntity($item, [
            'name' => 'Test',
        ], accessible: [
            'name' => false,
        ]);

        $this->assertNull(
            $item->get('name')
        );
        $this->assertArraysAreIdentical(
            [
                '*' => false,
                'name' => true,
            ],
            $item->getAccessible()
        );
    }

    public function testPatchEntityAssociated(): void
    {
        $Users = $this->modelRegistry->use('Users');

        $user = $Users->newEntity([
            'name' => 'Test',
        ]);

        $Users->patchEntity($user, [
            'posts' => [
                [
                    'title' => 'Test 1',
                    'content' => 'This is the content.',
                    'tags' => [
                        [
                            'tag' => 'test1',
                        ],
                        [
                            'tag' => 'test2',
                        ],
                    ],
                ],
                [
                    'title' => 'Test 2',
                    'content' => 'This is the content.',
                    'tags' => [
                        [
                            'tag' => 'test3',
                        ],
                        [
                            'tag' => 'test4',
                        ],
                    ],
                ],
            ],
            'address' => [
                'suburb' => 'Test',
            ],
        ], associated: [
            'Posts',
        ]);

        $this->assertInstanceOf(
            Post::class,
            $user->posts[0]
        );

        $this->assertInstanceOf(
            Post::class,
            $user->posts[1]
        );

        $this->assertNull(
            $user->address
        );

        $this->assertNull(
            $user->posts[0]->tags
        );

        $this->assertNull(
            $user->posts[1]->tags
        );
    }

    public function testPatchEntityBelongsTo(): void
    {
        $Addresses = $this->modelRegistry->use('Addresses');

        $address = $Addresses->newEntity([
            'suburb' => 'Test',
            'user' => [
                'id' => 1,
                'name' => 'Test 1',
            ],
        ]);

        $address->clean();
        $address->user->clean();

        $Addresses->patchEntity($address, [
            'user' => [
                'id' => 1,
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $address->isDirty()
        );

        $this->assertTrue(
            $address->user->isDirty()
        );
    }

    public function testPatchEntityBelongsToAccessible(): void
    {
        $Addresses = $this->modelRegistry->use('Addresses');

        $address = $Addresses->newEntity([
            'suburb' => 'Test',
            'user' => [
                'id' => 1,
                'name' => 'Test 1',
            ],
        ]);

        $address->clean();
        $address->user->clean();

        $Addresses->patchEntity($address, [
            'user' => [
                'id' => 1,
                'name' => 'Test 2',
            ],
        ], associated: [
            'Users' => [
                'accessible' => [
                    'name' => false,
                ],
            ],
        ]);

        $this->assertSame(
            'Test 1',
            $address->user->name
        );
    }

    public function testPatchEntityBelongsToInaccessible(): void
    {
        $Addresses = $this->modelRegistry->use('Addresses');
        $address = $Addresses->newEntity([
            'suburb' => 'Test',
            'user' => [
                'name' => 'Test 1',
            ],
        ]);

        $this->assertTrue(
            $Addresses->save($address)
        );

        $user = $address->user;
        $address->setAccess('user', false);

        $Addresses->patchEntity($address, [
            'user' => [
                'id' => $user->id,
                'name' => 'Test 2',
            ],
        ]);

        $this->assertSame(
            $user,
            $address->user
        );
        $this->assertSame(
            'Test 1',
            $user->name
        );
        $this->assertFalse(
            $user->isDirty()
        );
        $this->assertTrue(
            $Addresses->save($address)
        );
        $this->assertNotNull(
            $user->id
        );
        $this->assertSame(
            'Test 1',
            $this->modelRegistry->use('Users')->get($user->id)?->name
        );
    }

    public function testPatchEntityBelongsToWithoutGuard(): void
    {
        $Addresses = $this->modelRegistry->use('Addresses');
        $address = $Addresses->newEmptyEntity();

        $address->setAccess('user', false);

        $Addresses->patchEntity($address, [
            'user' => [
                'name' => 'Test',
            ],
        ], guard: false);

        $this->assertSame(
            'Test',
            $address->user->name
        );
    }

    public function testPatchEntityContain(): void
    {
        $Users = $this->modelRegistry->use('Users');

        $user = $Users->newEntity([
            'name' => 'Test',
        ]);

        $Users->patchEntity($user, [
            'posts' => [
                [
                    'title' => 'Test 1',
                    'content' => 'This is the content.',
                    'tags' => [
                        [
                            'tag' => 'test1',
                        ],
                        [
                            'tag' => 'test2',
                        ],
                    ],
                ],
                [
                    'title' => 'Test 2',
                    'content' => 'This is the content.',
                    'tags' => [
                        [
                            'tag' => 'test3',
                        ],
                        [
                            'tag' => 'test4',
                        ],
                    ],
                ],
            ],
            'address' => [
                'suburb' => 'Test',
            ],
        ], associated: [
            'Posts.Tags',
            'Addresses',
        ]);

        $this->assertInstanceOf(
            Post::class,
            $user->posts[0]
        );

        $this->assertInstanceOf(
            Post::class,
            $user->posts[1]
        );

        $this->assertInstanceOf(
            Address::class,
            $user->address
        );

        $this->assertInstanceOf(
            Tag::class,
            $user->posts[0]->tags[0]
        );

        $this->assertInstanceOf(
            Tag::class,
            $user->posts[0]->tags[1]
        );

        $this->assertInstanceOf(
            Tag::class,
            $user->posts[1]->tags[0]
        );

        $this->assertInstanceOf(
            Tag::class,
            $user->posts[1]->tags[1]
        );
    }

    public function testPatchEntityHasMany(): void
    {
        $Users = $this->modelRegistry->use('Users');

        $user = $Users->newEntity([
            'name' => 'Test',
            'posts' => [
                [
                    'id' => 1,
                    'title' => 'Test 1',
                    'content' => 'This is the content.',
                ],
                [
                    'id' => 2,
                    'title' => 'Test 2',
                    'content' => 'This is the content.',
                ],
            ],
        ]);

        $user->clean();
        $user->posts[0]->clean();
        $user->posts[1]->clean();

        $Users->patchEntity($user, [
            'posts' => [
                [
                    'id' => 1,
                    'title' => 'Test 3',
                ],
                [
                    'id' => 2,
                    'title' => 'Test 4',
                ],
            ],
        ]);

        $this->assertTrue(
            $user->isDirty()
        );

        $this->assertTrue(
            $user->posts[0]->isDirty()
        );

        $this->assertTrue(
            $user->posts[1]->isDirty()
        );
    }

    public function testPatchEntityHasManyAccessible(): void
    {
        $Users = $this->modelRegistry->use('Users');

        $user = $Users->newEntity([
            'name' => 'Test',
            'posts' => [
                [
                    'id' => 1,
                    'title' => 'Test 1',
                    'content' => 'This is the content.',
                ],
                [
                    'id' => 2,
                    'title' => 'Test 2',
                    'content' => 'This is the content.',
                ],
            ],
        ]);

        $user->clean();
        $user->posts[0]->clean();
        $user->posts[1]->clean();

        $Users->patchEntity($user, [
            'posts' => [
                [
                    'id' => 1,
                    'title' => 'Test 3',
                ],
                [
                    'id' => 2,
                    'title' => 'Test 4',
                ],
            ],
        ], associated: [
            'Posts' => [
                'accessible' => [
                    'title' => false,
                ],
            ],
        ]);

        $this->assertSame(
            'Test 1',
            $user->posts[0]->title
        );

        $this->assertSame(
            'Test 2',
            $user->posts[1]->title
        );
    }

    public function testPatchEntityHasManyDuplicateKeys(): void
    {
        $Users = $this->modelRegistry->use('Users');

        $user = $Users->newEntity([
            'posts' => [
                ['id' => 1, 'title' => 'First'],
                ['id' => 1, 'title' => 'Second'],
                ['id' => 2, 'title' => 'Third'],
            ],
        ], new: false);

        [$first, $second, $third] = $user->posts;

        $Users->patchEntity($user, [
            'posts' => [
                '2',
                ['id' => '1', 'title' => 'Updated'],
                ['id' => 1, 'content' => 'New content'],
            ],
        ]);

        $this->assertSame(
            [$third, $first, $first],
            $user->posts
        );

        $this->assertSame(
            'Updated',
            $first->title
        );

        $this->assertSame(
            'New content',
            $first->content
        );

        $this->assertSame(
            'Second',
            $second->title
        );
    }

    public function testPatchEntityHasManyInaccessible(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $user = $Users->newEntity([
            'name' => 'Test',
            'posts' => [
                [
                    'title' => 'Test',
                ],
            ],
        ]);

        $this->assertTrue(
            $Users->save($user)
        );

        $posts = $user->posts;
        $user->setAccess('posts', false);

        $Users->patchEntity($user, [
            'name' => 'Updated',
            'posts' => [],
        ]);

        $this->assertSame(
            $posts,
            $user->posts
        );
        $this->assertTrue(
            $Users->save($user)
        );
        $this->assertSame(
            1,
            $this->modelRegistry->use('Posts')->find()->count()
        );
    }

    public function testPatchEntityHasManyMissingKey(): void
    {
        $Users = $this->modelRegistry->use('Users');

        $user = $Users->newEntity([
            'posts' => [
                ['title' => 'Original'],
            ],
        ]);

        $post = $user->posts[0];

        $Users->patchEntity($user, [
            'posts' => [
                ['title' => 'New'],
                ['id' => null, 'title' => 'Updated'],
            ],
        ]);

        $this->assertNotSame(
            $post,
            $user->posts[0]
        );

        $this->assertSame(
            'New',
            $user->posts[0]->title
        );

        $this->assertSame(
            $post,
            $user->posts[1]
        );

        $this->assertSame(
            'Updated',
            $post->title
        );
    }

    public function testPatchEntityHasManyUnsavedChildren(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $user = $Users->newEntity([
            'posts' => [
                ['title' => 'First'],
                ['title' => 'Second'],
            ],
        ]);

        [$first, $second] = $user->posts;

        $Users->patchEntity($user, [
            'posts' => [
                ['id' => null, 'title' => 'Updated first'],
                ['id' => '', 'title' => 'Updated second'],
                ['id' => null, 'title' => 'Third'],
            ],
        ]);

        $this->assertSame($first, $user->posts[0]);
        $this->assertSame($second, $user->posts[1]);

        $this->assertSame('Updated first', $first->title);
        $this->assertSame('Updated second', $second->title);
        $this->assertSame('Third', $user->posts[2]->title);
    }

    public function testPatchEntityHasOne(): void
    {
        $Users = $this->modelRegistry->use('Users');

        $user = $Users->newEntity([
            'name' => 'Test',
            'address' => [
                'id' => 1,
                'suburb' => 'Test 1',
            ],
        ]);

        $user->clean();
        $user->address->clean();

        $Users->patchEntity($user, [
            'address' => [
                'id' => 1,
                'suburb' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $user->isDirty()
        );

        $this->assertTrue(
            $user->address->isDirty()
        );
    }

    public function testPatchEntityHasOneAccessible(): void
    {
        $Users = $this->modelRegistry->use('Users');

        $user = $Users->newEntity([
            'name' => 'Test',
            'address' => [
                'id' => 1,
                'suburb' => 'Test 1',
            ],
        ]);

        $user->clean();
        $user->address->clean();

        $Users->patchEntity($user, [
            'address' => [
                'id' => 1,
                'suburb' => 'Test 2',
            ],
        ], associated: [
            'Addresses' => [
                'accessible' => [
                    'suburb' => false,
                ],
            ],
        ]);

        $this->assertSame(
            'Test 1',
            $user->address->suburb
        );
    }

    public function testPatchEntityManyToMany(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $post = $Posts->newEntity([
            'user_id' => 1,
            'title' => 'Test',
            'content' => 'This is the content.',
            'tags' => [
                [
                    'id' => 1,
                    'tag' => 'test1',
                ],
            ],
        ]);

        $post->clean();

        $Posts->patchEntity($post, [
            'tags' => [
                [
                    'id' => 1,
                    'tag' => 'test2',
                ],
            ],
        ]);

        $this->assertTrue(
            $post->isDirty()
        );
    }

    public function testPatchEntityManyToManyAccessible(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $post = $Posts->newEntity([
            'user_id' => 1,
            'title' => 'Test',
            'content' => 'This is the content.',
            'tags' => [
                [
                    'id' => 1,
                    'tag' => 'test1',
                ],
            ],
        ]);

        $post->clean();

        $Posts->patchEntity($post, [
            'tags' => [
                [
                    'id' => 1,
                    'tag' => 'test2',
                ],
            ],
        ], associated: [
            'Tags' => [
                'accessible' => [
                    'tag' => false,
                ],
            ],
        ]);

        $this->assertSame(
            'test1',
            $post->tags[0]->tag
        );
    }

    public function testPatchEntityManyToManyCompositeKeys(): void
    {
        $Orders = $this->modelRegistry->use('Orders');

        $order = $Orders->newEntity([
            'products' => [
                ['tenant_id' => 1, 'id' => 7, 'name' => 'Keyboard'],
                ['tenant_id' => 2, 'id' => 7, 'name' => 'Mouse'],
            ],
        ], new: false);

        [$keyboard, $mouse] = $order->get('products');

        $Orders->patchEntity($order, [
            'products' => [
                ['id' => '7', 'name' => 'Updated', 'tenant_id' => '2'],
                ['id' => 7, 'name' => 'New'],
                ['tenant_id' => 1, 'id' => 7],
            ],
        ]);

        $products = $order->get('products');

        $this->assertSame(
            $mouse,
            $products[0]
        );

        $this->assertSame(
            'Updated',
            $mouse->get('name')
        );

        $this->assertTrue(
            $products[1]->isNew()
        );

        $this->assertSame(
            'New',
            $products[1]->get('name')
        );

        $this->assertSame(
            $keyboard,
            $products[2]
        );

        $this->assertSame(
            'Keyboard',
            $keyboard->get('name')
        );
    }

    public function testPatchEntityManyToManyJoinData(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $post = $Posts->newEntity([
            'title' => 'Test',
            'tags' => [
                ['id' => 1, 'tag' => 'Original'],
            ],
        ], new: false);

        $tag = $post->tags[0];

        $Posts->patchEntity($post, [
            'tags' => [
                ['id' => 1, '_joinData' => ['value' => 11]],
                ['id' => 2, 'tag' => 'New', '_joinData' => ['value' => 22]],
            ],
        ]);

        $this->assertSame(
            $tag,
            $post->tags[0]
        );

        $this->assertSame(
            11,
            $tag->_joinData->value
        );

        $this->assertTrue(
            $post->tags[1]->isNew()
        );

        $this->assertSame(
            22,
            $post->tags[1]->_joinData->value
        );
    }

    public function testPatchEntityManyToManyOnlyIdsInaccessible(): void
    {
        $Posts = $this->modelRegistry->use('Posts');
        $post = $Posts->newEmptyEntity();

        $post->setAccess('tags', false);

        $Posts->patchEntity($post, [
            'tags' => [1],
        ], associated: [
            'Tags' => [
                'onlyIds' => true,
            ],
        ]);

        $this->assertNull(
            $post->tags
        );
        $this->assertFalse(
            $post->isDirty('tags')
        );
    }
}
