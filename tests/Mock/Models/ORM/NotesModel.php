<?php
declare(strict_types=1);

namespace Tests\Mock\Models\ORM;

use Fyre\ORM\Attributes\MorphTo;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Relationships\MorphTo as MorphToRelationship;
use Fyre\ORM\Traits\SoftDeleteTrait;

/**
 * @extends Model<Entity>
 *
 * @property MorphToRelationship<static> $Subject
 */
#[MorphTo('Subject', [
    'types' => [
        'item' => 'Items',
        'post' => 'Posts',
    ],
])]
class NotesModel extends Model
{
    use SoftDeleteTrait;
}
