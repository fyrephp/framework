<?php
declare(strict_types=1);

namespace Tests\Mock\Models\ORM;

use Closure;
use Fyre\DB\Expressions\ConditionExpression;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Override;

use function strtoupper;

/**
 * @extends Model<Entity>
 */
class CustomItemsModel extends Model
{
    #[Override]
    protected string $table = 'items';

    #[Override]
    public function deleteAll(array|Closure|ConditionExpression|string $conditions): int
    {
        return 0;
    }

    #[Override]
    public function updateAll(array $data, array|Closure|ConditionExpression|string $conditions): int
    {
        $data['name'] = strtoupper($data['name']);

        return parent::updateAll($data, $conditions);
    }
}
