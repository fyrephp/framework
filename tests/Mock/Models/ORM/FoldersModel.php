<?php
declare(strict_types=1);

namespace Tests\Mock\Models\ORM;

use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Traits\TreeTrait;
use Override;

/**
 * @extends Model<Entity>
 */
class FoldersModel extends Model
{
    use TreeTrait;

    #[Override]
    public function initialize(): void
    {
        $this->parentField = 'parent_code';
    }
}
