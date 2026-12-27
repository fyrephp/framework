<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use Tests\Mock\Enums\Status;

trait SchemaTestTrait
{
    public function testAliasField(): void
    {
        $this->assertSame(
            'Items.name',
            $this->modelRegistry->use('Items')->aliasField('name')
        );
    }

    public function testGetAlias(): void
    {
        $this->assertSame(
            'TestItems',
            $this->modelRegistry->use('TestItems')->getAlias()
        );
    }

    public function testGetAutoIncrementKey(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $CompositeItems = $this->modelRegistry->use('CompositeItems');

        $this->assertSame(
            'id',
            $Items->getAutoIncrementKey()
        );

        $this->assertNull(
            $CompositeItems->getAutoIncrementKey()
        );
    }

    public function testGetAutoIncrementKeyAfterTableChange(): void
    {
        $Items = $this->modelRegistry->use('CompositeItems');

        $this->assertNull(
            $Items->getAutoIncrementKey()
        );

        $Items->setTable('items');

        $this->assertSame(
            ['id'],
            $Items->getPrimaryKey()
        );

        $this->assertSame(
            'id',
            $Items->getAutoIncrementKey()
        );

        $item = $Items->newEntity(['name' => 'Test']);
        $Items->saveOrFail($item);

        $this->assertNotNull(
            $item->get('id')
        );

        $Items->setTable('composite_items');

        $this->assertNull(
            $Items->getAutoIncrementKey()
        );
    }

    public function testGetDisplayName(): void
    {
        $this->assertSame(
            'name',
            $this->modelRegistry->use('Items')->getDisplayName()
        );
    }

    public function testGetEnumClass(): void
    {
        $this->assertSame(
            Status::class,
            $this->modelRegistry->use('EnumItems')->getSchema()->getEnumClass('name')
        );
    }

    public function testGetPrimaryKey(): void
    {
        $this->assertArraysAreIdentical(
            ['id'],
            $this->modelRegistry->use('Items')->getPrimaryKey()
        );
    }

    public function testGetRouteKey(): void
    {
        $this->assertSame(
            'id',
            $this->modelRegistry->use('Items')->getRouteKey()
        );
    }

    public function testGetSchema(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $this->assertSame(
            $this->schemaRegistry->use($Items->getConnection())->table('items'),
            $Items->getSchema()
        );
    }

    public function testGetTable(): void
    {
        $this->assertSame(
            'test_items',
            $this->modelRegistry->use('TestItems')->getTable()
        );
    }

    public function testSetAlias(): void
    {
        $TestItems = $this->modelRegistry->use('TestItems');

        $this->assertSame(
            $TestItems,
            $TestItems->setAlias('TestAlias')
        );

        $this->assertSame(
            'TestAlias',
            $TestItems->getAlias()
        );
    }

    public function testSetDisplayName(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $this->assertSame(
            $Items,
            $Items->setDisplayName('value')
        );

        $this->assertSame(
            'value',
            $Items->getDisplayName()
        );
    }

    public function testSetTable(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $this->assertSame(
            $Items,
            $Items->setTable('test_table')
        );

        $this->assertSame(
            'test_table',
            $Items->getTable()
        );
    }
}
