<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships\Traits;

use Fyre\DB\Expressions\ConditionExpression;
use Fyre\ORM\Entity;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\ModelRegistry;
use Fyre\ORM\Relationship;
use Fyre\ORM\Relationships\MorphTo;
use Fyre\Utility\Inflector;
use InvalidArgumentException;
use Override;

use function array_map;
use function is_string;

/**
 * Shares the inverse reference used by MorphOne and MorphMany.
 *
 * @internal
 *
 * @phpstan-require-extends Relationship
 */
trait MorphTrait
{
    protected string $inverse;

    /**
     * Constructs a polymorphic child relationship.
     *
     * @param ModelRegistry $modelRegistry The ModelRegistry.
     * @param Inflector $inflector The Inflector.
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     */
    public function __construct(ModelRegistry $modelRegistry, Inflector $inflector, string $name, array $options = [])
    {
        parent::__construct($modelRegistry, $inflector, $name, $options);

        if (!is_string($options['inverse'] ?? null) || $options['inverse'] === '') {
            throw new InvalidArgumentException('A morph relationship requires an inverse.');
        }

        $this->inverse = $options['inverse'];
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getBindingKey(): array|string
    {
        return $this->getInverse()->getBindingKeyFor($this->source);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getForeignKey(): array|string
    {
        return $this->getInverse()->getForeignKey();
    }

    /**
     * Returns the inverse relationship on the child.
     *
     * @return MorphTo The inverse relationship.
     */
    public function getInverse(): MorphTo
    {
        $inverse = $this->getTarget() |> MorphTo::inverse(?, $this->inverse);
        $inverse->validateKeys($this->source, $this->foreignKey ?? null, $this->bindingKey ?? null);

        return $inverse;
    }

    /**
     * Checks all children before any foreign keys are changed.
     *
     * @param Entity $parent The parent entity.
     * @param Entity[] $children The children.
     */
    protected function checkChildren(Entity $parent, array $children): void
    {
        if ($children === []) {
            return;
        }

        if ($this->source->getConnection() !== $this->getTarget()->getConnection()) {
            throw new OrmException('Morph relationships must be saved on the same connection.');
        }

        $values = $this->getForeignKeyValues($parent);

        $references = array_map(
            static fn(Entity $child): array => [
                'entity' => $child,
                'values' => $values,
            ],
            $children
        );

        $this->getInverse()->checkOwnership($references);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function getForeignKeyValues(Entity $parent): array
    {
        $inverse = $this->getInverse();

        return [
            $inverse->getTypeField() => $inverse->getTypeFor($this->source),
            ...parent::getForeignKeyValues($parent),
        ];
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function getNullableFields(): array
    {
        return $this->getInverse()->getNullableFields();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function getTargetConstraints(string $alias): ConditionExpression
    {
        $inverse = $this->getInverse();
        $field = $inverse->getTypeField() |> $this->getTarget()->aliasField(?, $alias);
        $type = $inverse->getTypeFor($this->source);

        return new ConditionExpression()->eq($field, $type);
    }
}
