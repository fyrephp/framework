<?php
declare(strict_types=1);

namespace Tests\Mock\Models\ORM;

use Fyre\ORM\Attributes\BelongsTo;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Relationships\BelongsTo as BelongsToRelationship;

/**
 * @extends Model<Entity>
 *
 * @property BelongsToRelationship<static, OrdersModel> $Orders
 */
#[BelongsTo('Orders', [
    'bindingKey' => ['tenant_id', 'id'],
    'foreignKey' => ['tenant_id', 'order_id'],
])]
class OrderItemsModel extends Model {}
