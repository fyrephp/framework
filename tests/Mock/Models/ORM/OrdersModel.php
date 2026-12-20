<?php
declare(strict_types=1);

namespace Tests\Mock\Models\ORM;

use Fyre\ORM\Attributes\HasMany;
use Fyre\ORM\Attributes\ManyToMany;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Relationships\HasMany as HasManyRelationship;
use Fyre\ORM\Relationships\ManyToMany as ManyToManyRelationship;

/**
 * @extends Model<Entity>
 *
 * @property HasManyRelationship<static, OrderItemsModel> $OrderItems
 * @property ManyToManyRelationship<static, Model, OrderItemsModel> $Products
 */
#[HasMany('OrderItems', [
    'foreignKey' => ['tenant_id', 'order_id'],
])]
#[ManyToMany('Products', [
    'classAlias' => 'CompositeItems',
    'through' => 'OrderItems',
    'foreignKey' => ['tenant_id', 'order_id'],
    'targetForeignKey' => ['tenant_id', 'item_id'],
])]
class OrdersModel extends Model {}
