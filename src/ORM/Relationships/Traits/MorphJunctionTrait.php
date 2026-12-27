<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships\Traits;

use Fyre\Core\Container;
use Fyre\DB\Expressions\ConditionExpression;
use Fyre\ORM\Entity;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Model;
use Fyre\ORM\ModelRegistry;
use Fyre\ORM\Relationships\BelongsTo;
use Fyre\ORM\Relationships\HasMany;
use Fyre\ORM\Relationships\ManyToMany;
use Fyre\Utility\Inflector;
use InvalidArgumentException;
use Override;

use function is_string;

/**
 * Shares junction loading and persistence between both morph directions.
 *
 * @internal
 *
 * @template TTarget of Model
 * @template TJunction of Model
 *
 * @phpstan-require-extends ManyToMany
 */
trait MorphJunctionTrait
{
    protected string $inverse;

    /**
     * Constructs a polymorphic junction relationship.
     *
     * @param Container $container The Container.
     * @param ModelRegistry $modelRegistry The ModelRegistry.
     * @param Inflector $inflector The Inflector.
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     */
    public function __construct(
        Container $container,
        ModelRegistry $modelRegistry,
        Inflector $inflector,
        string $name,
        array $options = []
    ) {
        if (!is_string($options['through'] ?? null) || $options['through'] === '') {
            throw new InvalidArgumentException('A morph junction requires a through model.');
        }

        if (!is_string($options['inverse'] ?? null) || $options['inverse'] === '') {
            throw new InvalidArgumentException('A morph relationship requires an inverse.');
        }

        parent::__construct($container, $modelRegistry, $inflector, $name, $options);

        $this->inverse = $options['inverse'];
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getSourceRelationship(): HasMany
    {
        if ($this->sourceRelationship) {
            return $this->sourceRelationship;
        }

        $junction = $this->getJunction();
        $conditions = $junction->getAlias() |> $this->getTargetConstraints(...);

        return parent::getSourceRelationship()
            ->setTarget($junction)
            ->setConditions($conditions);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function saveRelated(
        Entity $entity,
        bool $saveRelated = true,
        bool $checkRules = true,
        bool $checkExists = true,
        bool $events = true,
        bool $clean = true,
        mixed ...$options
    ): bool {
        $relations = $this->getProperty() |> $entity->get(...);

        if ($relations === null) {
            return true;
        }

        $connection = $this->source->getConnection();

        if (
            $this->getJunction()->getConnection() !== $connection ||
            $this->getTarget()->getConnection() !== $connection
        ) {
            throw new OrmException('Morph relationships must be saved on the same connection.');
        }

        return parent::saveRelated(
            $entity,
            $saveRelated,
            $checkRules,
            $checkExists,
            $events,
            $clean,
            ...$options
        );
    }

    /**
     * Builds a target for this junction query without registering it on the shared model.
     *
     * @param string|string[]|null $bindingKey The target binding key.
     * @return BelongsTo<TJunction, TTarget> The target relationship.
     */
    protected function buildTargetRelationship(array|string|null $bindingKey = null): BelongsTo
    {
        return $this->container->build(BelongsTo::class, [
            'name' => $this->name,
            'options' => [
                'source' => $this->getJunction(),
                'foreignKey' => $this->getTargetForeignKey(),
                'bindingKey' => $bindingKey,
            ],
        ])->setTarget($this->getTarget());
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function getForeignKeyValues(Entity $parent): array
    {
        $inverse = $this->getInverse();
        $type = $this->getMorphModel() |> $inverse->getTypeFor(...);

        return [
            $inverse->getTypeField() => $type,
            ...parent::getForeignKeyValues($parent),
        ];
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function getTargetConstraints(string $alias): ConditionExpression
    {
        $inverse = $this->getInverse();
        $field = $inverse->getTypeField() |> $this->getJunction()->aliasField(?, $alias);
        $type = $this->getMorphModel() |> $inverse->getTypeFor(...);

        return new ConditionExpression()->eq($field, $type);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function getTargetContain(array|string|null $contain): array
    {
        $options = parent::getTargetContain($contain);
        $options[$this->name]['relationship'] = $this->getTargetRelationship();

        return $options;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function setJunctionValues(array $references): void
    {
        $this->getInverse()->checkOwnership($references);

        parent::setJunctionValues($references);
    }
}
