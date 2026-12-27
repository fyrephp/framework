<?php
declare(strict_types=1);

namespace Fyre\ORM\Traits;

use Closure;
use Fyre\Core\Lang;
use Fyre\DB\Expressions\ConditionExpression;
use Fyre\DB\QueryGenerator;
use Fyre\Event\Event;
use Fyre\Event\EventManager;
use Fyre\ORM\Entity;
use Fyre\ORM\Events\AfterSave;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Model;
use Fyre\ORM\Queries\SelectQuery;

use function array_first;
use function count;

/**
 * Adds tree traversal to models with a nullable parent key.
 *
 * @template TEntity of Entity = Entity
 *
 * @phpstan-require-extends Model<TEntity>
 */
trait TreeTrait
{
    protected string $parentField = 'parent_id';

    /**
     * Finds the ancestors of a node.
     *
     * @param int|string $id The node ID.
     * @param bool $includeSelf Whether to include the starting node.
     * @param array<mixed>|string|null $fields The SELECT fields.
     * @param array<mixed>|string|null $contain The contain relationships.
     * @param array<array<string, mixed>>|null $join The JOIN tables.
     * @param array<mixed>|Closure|ConditionExpression|string|null $conditions The WHERE conditions.
     * @param array<string>|string|null $orderBy The ORDER BY fields.
     * @param string|string[]|null $groupBy The GROUP BY fields.
     * @param array<mixed>|Closure|ConditionExpression|string|null $having The HAVING conditions.
     * @param int|null $limit The LIMIT clause.
     * @param int|null $offset The OFFSET clause.
     * @param string|null $epilog The epilog.
     * @param string $connectionType The connection type.
     * @param string|null $alias The alias.
     * @param bool|null $autoFields Whether the query uses auto fields.
     * @param mixed ...$options The find options.
     * @return SelectQuery<TEntity> The query.
     */
    public function findAncestors(
        int|string $id,
        bool $includeSelf = false,
        array|string|null $fields = null,
        array|string|null $contain = null,
        array|null $join = null,
        array|Closure|ConditionExpression|string|null $conditions = null,
        array|string|null $orderBy = null,
        array|string|null $groupBy = null,
        array|Closure|ConditionExpression|string|null $having = null,
        int|null $limit = null,
        int|null $offset = null,
        string|null $epilog = null,
        string $connectionType = Model::READ,
        string|null $alias = null,
        bool|null $autoFields = null,
        mixed ...$options
    ): SelectQuery {
        $query = $this->find(
            $fields,
            $contain,
            $join,
            $conditions,
            $orderBy,
            $groupBy,
            $having,
            $limit,
            $offset,
            $epilog,
            $connectionType,
            $alias,
            $autoFields,
            ...$options
        );

        return $this->findTreeNodes($query, $id, $includeSelf, ancestors: true);
    }

    /**
     * Finds the immediate children of a node, or the roots when no ID is given.
     *
     * @param int|string|null $id The parent ID.
     * @param array<mixed>|string|null $fields The SELECT fields.
     * @param array<mixed>|string|null $contain The contain relationships.
     * @param array<array<string, mixed>>|null $join The JOIN tables.
     * @param array<mixed>|Closure|ConditionExpression|string|null $conditions The WHERE conditions.
     * @param array<string>|string|null $orderBy The ORDER BY fields.
     * @param string|string[]|null $groupBy The GROUP BY fields.
     * @param array<mixed>|Closure|ConditionExpression|string|null $having The HAVING conditions.
     * @param int|null $limit The LIMIT clause.
     * @param int|null $offset The OFFSET clause.
     * @param string|null $epilog The epilog.
     * @param string $connectionType The connection type.
     * @param string|null $alias The alias.
     * @param bool|null $autoFields Whether the query uses auto fields.
     * @param mixed ...$options The find options.
     * @return SelectQuery<TEntity> The query.
     */
    public function findChildren(
        int|string|null $id = null,
        array|string|null $fields = null,
        array|string|null $contain = null,
        array|null $join = null,
        array|Closure|ConditionExpression|string|null $conditions = null,
        array|string|null $orderBy = null,
        array|string|null $groupBy = null,
        array|Closure|ConditionExpression|string|null $having = null,
        int|null $limit = null,
        int|null $offset = null,
        string|null $epilog = null,
        string $connectionType = Model::READ,
        string|null $alias = null,
        bool|null $autoFields = null,
        mixed ...$options
    ): SelectQuery {
        $query = $this->find(
            $fields,
            $contain,
            $join,
            $conditions,
            $orderBy,
            $groupBy,
            $having,
            $limit,
            $offset,
            $epilog,
            $connectionType,
            $alias,
            $autoFields,
            ...$options
        );

        $parent = $this->aliasField($this->parentField, $alias);

        return QueryGenerator::combineConditions([$parent], [$id]) |> $query->where(...);
    }

    /**
     * Finds the descendants of a node.
     *
     * @param int|string $id The node ID.
     * @param bool $includeSelf Whether to include the starting node.
     * @param array<mixed>|string|null $fields The SELECT fields.
     * @param array<mixed>|string|null $contain The contain relationships.
     * @param array<array<string, mixed>>|null $join The JOIN tables.
     * @param array<mixed>|Closure|ConditionExpression|string|null $conditions The WHERE conditions.
     * @param array<string>|string|null $orderBy The ORDER BY fields.
     * @param string|string[]|null $groupBy The GROUP BY fields.
     * @param array<mixed>|Closure|ConditionExpression|string|null $having The HAVING conditions.
     * @param int|null $limit The LIMIT clause.
     * @param int|null $offset The OFFSET clause.
     * @param string|null $epilog The epilog.
     * @param string $connectionType The connection type.
     * @param string|null $alias The alias.
     * @param bool|null $autoFields Whether the query uses auto fields.
     * @param mixed ...$options The find options.
     * @return SelectQuery<TEntity> The query.
     */
    public function findDescendants(
        int|string $id,
        bool $includeSelf = false,
        array|string|null $fields = null,
        array|string|null $contain = null,
        array|null $join = null,
        array|Closure|ConditionExpression|string|null $conditions = null,
        array|string|null $orderBy = null,
        array|string|null $groupBy = null,
        array|Closure|ConditionExpression|string|null $having = null,
        int|null $limit = null,
        int|null $offset = null,
        string|null $epilog = null,
        string $connectionType = Model::READ,
        string|null $alias = null,
        bool|null $autoFields = null,
        mixed ...$options
    ): SelectQuery {
        $query = $this->find(
            $fields,
            $contain,
            $join,
            $conditions,
            $orderBy,
            $groupBy,
            $having,
            $limit,
            $offset,
            $epilog,
            $connectionType,
            $alias,
            $autoFields,
            ...$options
        );

        return $this->findTreeNodes($query, $id, $includeSelf, ancestors: false);
    }

    /**
     * Checks that the saved parent chain reaches a root before the transaction commits.
     *
     * @internal
     *
     * @param Event $event The Event.
     * @param TEntity $entity The entity.
     */
    #[AfterSave(EventManager::PRIORITY_HIGH)]
    public function handleSaveTree(Event $event, Entity $entity): void
    {
        if (!$entity->isDirty($this->parentField)) {
            return;
        }

        $parentId = $entity->get($this->parentField);

        if ($parentId === null) {
            return;
        }

        $parent = $this->aliasField($this->parentField);

        $roots = $this->findAncestors(
            $parentId,
            includeSelf: true,
            conditions: new ConditionExpression()->isNull($parent),
            connectionType: Model::WRITE,
            autoFields: false,
            events: false
        );

        if ($roots->count() > 0) {
            return;
        }

        $message = $this->container->use(Lang::class)
            ->get('RuleSet.invalidParent') ?? 'invalid';

        $entity->setError($this->parentField, $message);
        $event->setResult(false);
    }

    /**
     * Follows parent links in either direction using a recursive common table expression.
     *
     * @param SelectQuery<TEntity> $query The query.
     * @param int|string $id The node ID.
     * @param bool $includeSelf Whether to include the starting node.
     * @param bool $ancestors Whether to follow links towards the root.
     * @return SelectQuery<TEntity> The query.
     *
     * @throws OrmException If the model does not have a single primary key.
     */
    protected function findTreeNodes(
        SelectQuery $query,
        int|string $id,
        bool $includeSelf,
        bool $ancestors
    ): SelectQuery {
        $primaryKeys = $this->getPrimaryKey();

        if (count($primaryKeys) !== 1) {
            throw new OrmException('Tree models require a single primary key column.');
        }

        $alias = $query->getAlias();
        $key = array_first($primaryKeys) |> $this->aliasField(?, $alias);
        $parent = $this->aliasField($this->parentField, $alias);

        $start = $this->selectQuery([
            ...$query->getOptions(),
            'alias' => $alias,
            'fields' => [
                '_id' => $key,
                '_parent' => $parent,
            ],
            'subquery' => true,
        ]);

        $step = clone $start;
        $conditions = $ancestors ?
            $step->expr()->equalFields($key, '_tree._parent') :
            $step->expr()->equalFields($parent, '_tree._id');

        $step->join([
            '_tree' => [
                'conditions' => $conditions,
            ],
        ]);

        // UNION visits each key pair once, even if the stored data contains a cycle.
        $start->where([$key => $id])
            ->union($step);

        $query->withRecursive(['_tree' => $start])
            ->join([
                '_tree' => [
                    'conditions' => $query->expr()->equalFields($key, '_tree._id'),
                ],
            ]);

        if (!$includeSelf) {
            $query->expr()->notEq($key, $id) |> $query->where(...);
        }

        return $query;
    }
}
