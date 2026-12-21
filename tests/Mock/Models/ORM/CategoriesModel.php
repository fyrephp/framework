<?php
declare(strict_types=1);

namespace Tests\Mock\Models\ORM;

use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Traits\SoftDeleteTrait;
use Fyre\ORM\Traits\TreeTrait;

/**
 * @extends Model<Entity>
 */
class CategoriesModel extends Model
{
    use SoftDeleteTrait;
    use TreeTrait;
}
