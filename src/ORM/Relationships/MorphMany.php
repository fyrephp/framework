<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships;

use Fyre\ORM\Model;
use Fyre\ORM\Relationships\Traits\MorphTrait;

/**
 * Defines a polymorphic has-many relationship.
 *
 * @template TSource of Model = Model
 * @template TTarget of Model = Model
 *
 * @extends HasMany<TSource, TTarget>
 */
class MorphMany extends HasMany
{
    use MorphTrait;
}
