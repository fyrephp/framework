<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships;

use Fyre\ORM\Model;
use Fyre\ORM\Relationships\Traits\MorphTrait;

/**
 * Defines a polymorphic has-one relationship.
 *
 * @template TSource of Model = Model
 * @template TTarget of Model = Model
 *
 * @extends HasOne<TSource, TTarget>
 */
class MorphOne extends HasOne
{
    use MorphTrait;
}
