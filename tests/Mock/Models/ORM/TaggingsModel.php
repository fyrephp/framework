<?php
declare(strict_types=1);

namespace Tests\Mock\Models\ORM;

use Fyre\ORM\Attributes\BelongsTo;
use Fyre\ORM\Attributes\MorphTo;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Relationships\BelongsTo as BelongsToRelationship;
use Fyre\ORM\Relationships\MorphTo as MorphToRelationship;

/**
 * @extends Model<Entity>
 *
 * @property MorphToRelationship<static> $Subject
 * @property BelongsToRelationship<static, TagsModel> $Tags
 */
#[BelongsTo('Tags')]
#[MorphTo('Subject', [
    'types' => [
        'item' => 'Items',
        'post' => 'Posts',
    ],
])]
class TaggingsModel extends Model {}
