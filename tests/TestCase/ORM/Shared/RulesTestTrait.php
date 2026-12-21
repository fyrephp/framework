<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared;

use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\StaticMacroTrait;
use Fyre\Form\Validator;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\ORM\RuleSet;

use function class_uses;

trait RulesTestTrait
{
    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(RuleSet::class)
        );
    }

    public function testExistsIn(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(['user_id'], 'Users'));

        $Posts->setRules($rules);

        $user = $Users->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Users->save($user)
        );

        $post = $Posts->newEntity([
            'user_id' => 1,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertTrue(
            $Posts->save($post)
        );
    }

    public function testExistsInCallback(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(
            ['user_id'],
            'Users',
            callback: static fn(SelectQuery $q): SelectQuery => $q->where(['id !=' => 1])
        ));

        $Posts->setRules($rules);

        $user = $Users->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Users->save($user)
        );

        $post = $Posts->newEntity([
            'user_id' => 1,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertFalse(
            $Posts->save($post)
        );
    }

    public function testExistsInInvalid(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(['user_id'], 'Users'));

        $Posts->setRules($rules);

        $post = $Posts->newEntity([
            'user_id' => 1,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertFalse(
            $Posts->save($post)
        );

        $this->assertArraysAreIdentical(
            [
                'user_id' => [
                    'The user_id must exist in the Users table.',
                ],
            ],
            $post->getErrors()
        );
    }

    public function testExistsInMissingRelationship(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Model `Posts` does not have a relationship to `Missing`.');

        $Posts = $this->modelRegistry->use('Posts');
        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);
        $rules->add(RuleSet::existsIn(['user_id'], 'Missing'));

        $post = $Posts->newEntity([
            'user_id' => 1,
        ], validate: false);

        $rules->validate($post);
    }

    public function testExistsInMorphDetached(): void
    {
        $Notes = $this->modelRegistry->use('Notes');

        $Notes->getRules()
            ->add(RuleSet::existsIn(['subject_id'], 'Subject'));

        $note = $Notes->newEntity([
            'subject_type' => null,
            'subject_id' => null,
        ]);

        $this->assertTrue(
            $Notes->save($note, saveRelated: false)
        );
    }

    public function testExistsInMorphIncompleteReference(): void
    {
        $Notes = $this->modelRegistry->use('Notes');

        $Notes->getRules()
            ->add(RuleSet::existsIn(['subject_id'], 'Subject'));

        $note = $Notes->newEntity(['subject_type' => 'post']);

        $this->assertFalse(
            $Notes->save($note, saveRelated: false)
        );

        $this->assertNotEmpty($note->getError('subject_id'));
    }

    public function testExistsInMorphTypeChange(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Notes]);
        $rules->add(RuleSet::existsIn(['subject_id'], 'Subject'));

        $Notes->setRules($rules);

        $Items->insertQuery()
            ->values([['id' => 42]])
            ->execute();

        $note = $Notes->newEntity([
            'subject_type' => 'item',
            'subject_id' => 42,
        ]);

        $this->assertTrue(
            $Notes->save($note)
        );

        $note->set('subject_type', 'post');

        $this->assertFalse(
            $Notes->save($note)
        );

        $this->assertNotEmpty($note->getError('subject_id'));
    }

    public function testExistsInNull(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(['user_id'], 'Users', allowNullableNulls: false));

        $Posts->setRules($rules);

        $post = $Posts->newEntity([
            'user_id' => null,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertFalse(
            $Posts->save($post)
        );

        $this->assertArraysAreIdentical(
            [
                'user_id' => [
                    'The user_id must exist in the Users table.',
                ],
            ],
            $post->getErrors()
        );
    }

    public function testExistsInNullNullable(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(['user_id'], 'Users'));

        $Posts->setRules($rules);

        $post = $Posts->newEntity([
            'user_id' => null,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertTrue(
            $Posts->save($post)
        );
    }

    public function testExistsInTargetFields(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(['title'], 'Users', targetFields: ['name']));

        $Posts->setRules($rules);

        $user = $Users->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Users->save($user)
        );

        $post = $Posts->newEntity([
            'user_id' => 1,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertTrue(
            $Posts->save($post)
        );
    }

    public function testIsClean(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isClean(['name']));

        $Items->setRules($rules);

        $item = $Items->newEntity([
            'name' => 'Test 1',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $item->name = 'Test 2';

        $this->assertFalse(
            $Items->save($item)
        );

        $this->assertArraysAreIdentical(
            [
                'name' => [
                    'The name cannot be modified.',
                ],
            ],
            $item->getErrors()
        );
    }

    public function testIsUnique(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name']));

        $Items->setRules($rules);

        $item1 = $Items->newEntity([
            'name' => 'Test',
        ]);

        $item2 = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item1)
        );

        $this->assertFalse(
            $Items->save($item2)
        );

        $this->assertArraysAreIdentical(
            [
                'name' => [
                    'The name must be unique.',
                ],
            ],
            $item2->getErrors()
        );
    }

    public function testIsUniqueCallback(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(
            ['name'],
            callback: static fn(SelectQuery $q): SelectQuery => $q->where(['name !=' => 'Test'])
        ));

        $Items->setRules($rules);

        $item1 = $Items->newEntity([
            'name' => 'Test',
        ]);

        $item2 = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item1)
        );

        $this->assertTrue(
            $Items->save($item2)
        );
    }

    public function testIsUniqueNull(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $validator = $this->container->build(Validator::class);
        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name'], allowMultipleNulls: false));

        $Items->setValidator($validator);
        $Items->setRules($rules);

        $item1 = $Items->newEntity([
            'name' => null,
        ]);

        $item2 = $Items->newEntity([
            'name' => null,
        ]);

        $this->assertTrue(
            $Items->save($item1)
        );

        $this->assertFalse(
            $Items->save($item2)
        );

        $this->assertArraysAreIdentical(
            [
                'name' => [
                    'The name must be unique.',
                ],
            ],
            $item2->getErrors()
        );
    }

    public function testIsUniqueNullMultiple(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $validator = $this->container->build(Validator::class);
        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name']));

        $Items->setValidator($validator);
        $Items->setRules($rules);

        $item1 = $Items->newEntity([
            'name' => null,
        ]);

        $item2 = $Items->newEntity([
            'name' => null,
        ]);

        $this->assertTrue(
            $Items->save($item1)
        );

        $this->assertTrue(
            $Items->save($item2)
        );
    }

    public function testIsUniqueSaveMany(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name']));

        $Items->setRules($rules);

        $items = $Items->newEntities([
            [
                'name' => 'Test',
            ],
            [
                'name' => 'Test',
            ],
        ]);

        $this->assertFalse(
            $Items->saveMany($items)
        );

        $this->assertArraysAreIdentical(
            [
                'name' => [
                    'The name must be unique.',
                ],
            ],
            $items[1]->getErrors()
        );
    }

    public function testIsUniqueSaveManyNull(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $validator = $this->container->build(Validator::class);
        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name'], allowMultipleNulls: false));

        $Items->setValidator($validator);
        $Items->setRules($rules);

        $items = $Items->newEntities([
            [
                'name' => null,
            ],
            [
                'name' => null,
            ],
        ]);

        $this->assertFalse(
            $Items->saveMany($items)
        );

        $this->assertArraysAreIdentical(
            [
                'name' => [
                    'The name must be unique.',
                ],
            ],
            $items[1]->getErrors()
        );
    }

    public function testIsUniqueUpdate(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name']));

        $Items->setRules($rules);

        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $item->setDirty('name', true);

        $this->assertTrue(
            $Items->save($item)
        );
    }

    public function testMacro(): void
    {
        $this->assertContains(
            StaticMacroTrait::class,
            class_uses(RuleSet::class)
        );
    }
}
