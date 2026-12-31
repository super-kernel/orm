<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Relation;

use Closure;
use SuperKernel\Mysql\Query\QueryBuilder;
use SuperKernel\Orm\Backend\BackendInterface;
use SuperKernel\Orm\Constants\RelationKind;
use SuperKernel\Orm\EntityQuery;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\InvalidEntityQueryException;
use SuperKernel\Orm\Identity\IdentityKey;
use SuperKernel\Orm\Mapping\ColumnValues;
use SuperKernel\Orm\Mapping\EntityMetadata;
use SuperKernel\Orm\Mapping\EntityMetadataRegistry;
use SuperKernel\Orm\Persistence\EntityLoader;
use SuperKernel\Orm\Query\ReadPlan;
use Throwable;

use function array_chunk;
use function array_column;
use function array_values;
use function count;
use function explode;
use function is_int;
use function is_string;
use function spl_object_id;
use function sprintf;

/**
 * Loads relations of entities eagerly: one statement for each relation and each chunk of distinct keys, whose rows
 * become entities through the coroutine's identity map, so that a related row already loaded gives that entity as it
 * is. Every load that asks for a relation sets it again.
 *
 * @internal
 */
final readonly class RelationLoader
{
    /** The most keys that one statement compares, so that a statement stays far below MySQL's placeholder limit. */
    private const int CHUNK = 1000;

    public function __construct(
        private BackendInterface       $backend,
        private EntityLoader           $loader,
        private EntityMetadataRegistry $registry,
    )
    {
    }

    /**
     * Add relation paths, such as 'posts' or 'posts.comments', to a tree of relations to load; an array keys the
     * constraint Closure of the last relation of each path by the path. A later constraint of a path replaces an
     * earlier one.
     *
     * @param array<string, EagerRelation>                  $tree
     * @param list<string|array<array-key, string|Closure>> $relations
     *
     * @return array<string, EagerRelation>
     *
     * @throws EntityMappingException         When a path names a property that declares no relation, or a relation's
     *                                        mapping is invalid
     * @throws InvalidEntityArgumentException When an array holds what is neither a path nor a constraint keyed by one
     */
    public function tree(EntityMetadata $metadata, array $tree, array $relations): array
    {
        $paths = [];

        foreach ($relations as $relation) {
            foreach (is_string($relation) ? [
                $relation,
            ] : $relation as $key => $value) {
                $paths[] = match (true) {
                    is_int($key) && is_string($value) => [
                        $value,
                        null,
                    ],
                    is_string($key) && $value instanceof Closure => [
                        $key,
                        $value,
                    ],
                    default => throw new InvalidEntityArgumentException(
                        'with() and load() take relation paths, or arrays that key a constraint Closure by its path.',
                    ),
                };
            }
        }

        foreach ($paths as [$path, $constraint]) {
            $owner = $metadata;
            $chain = [];

            foreach (explode('.', $path) as $property) {
                $chain[] = $relation = $this->registry->relation($owner, $property);
                $owner = $relation->target;
            }

            $branch = [];

            for ($index = count($chain) - 1; 0 <= $index; --$index) {
                $branch = [
                    $chain[$index]->property->getName() => new EagerRelation(
                        $chain[$index],
                        count($chain) - 1 === $index ? $constraint : null,
                        $branch,
                    ),
                ];
            }

            $tree = EagerRelations::merge($tree, $branch);
        }

        return $tree;
    }

    /**
     * Set each relation of the tree on every entity, and the relations below it on the related entities. An entity
     * whose key is null relates to no entity.
     *
     * @param list<object>                 $entities Entities of the class that the metadata describes
     * @param array<string, EagerRelation> $tree
     *
     * @throws EntityMappingException         When an entity's key property is not initialized, or a row cannot be
     *                                        hydrated
     * @throws InvalidEntityArgumentException When a constraint returns no query of the related class, or a column
     *                                        type refuses a key
     * @throws InvalidEntityQueryException    When a constraint limits or offsets its query
     * @throws Throwable                      When a constraint throws, or acquiring the database or running a
     *                                        statement fails, which passes unchanged
     */
    public function load(EntityMetadata $metadata, array $entities, array $tree): void
    {
        foreach ($tree as $node) {
            $relation = $node->relation;
            $target = $relation->target;
            $connection = $target->connection;
            $location = $metadata->class->getName() . '::$' . $relation->property->getName();
            $timeZone = $this->backend->timeZone($connection);
            $plan = new ReadPlan();
            $conditions = null;

            if (null !== $node->constraint) {
                $built = ($node->constraint)(new EntityQuery(
                    $target,
                    $this->backend->table($connection, $target->table),
                    $this->loader,
                    $this,
                    $timeZone,
                ));

                if (!$built instanceof EntityQuery) {
                    throw new InvalidEntityArgumentException(
                        'A relation constraint must return the query that it built.',
                    );
                }

                $scope = $built->relationScope();

                if ($target->class->getName() !== $scope->metadata->class->getName()) {
                    throw new InvalidEntityArgumentException(sprintf(
                        'The constraint of %s must return a query of %s.',
                        $location,
                        $target->class->getName(),
                    ));
                }

                $plan = $scope->plan;
                $plan->range->assertUnlimited();
                $conditions = $scope->conditions;
            }

            $owners = [];
            $keys = [];

            foreach ($entities as $entity) {
                foreach ($relation->localKey as $column) {
                    if (!$column->property->isInitialized($entity)) {
                        throw new EntityMappingException(sprintf(
                            '%s::$%s must be initialized to load %s.',
                            $metadata->class->getName(),
                            $column->property->getName(),
                            $location,
                        ));
                    }
                }

                $criteria = RelationKeys::criteria($relation->localKey, $relation->remoteKey, $entity, $timeZone);
                $key = null === $criteria ? null : IdentityKey::ofTuple($criteria) ?? throw new EntityMappingException(
                    sprintf('The key of %s holds a value that cannot be compared.', $location),
                );

                if (null !== $key && null !== $criteria) {
                    $keys[$key] = $criteria;
                }

                $owners[] = [
                    $entity,
                    $key,
                ];
            }

            $related = [];
            $loaded = [];

            foreach (array_chunk($keys, self::CHUNK) as $chunk) {
                // Every key has one column until composite keys come, which compare as a row value IN instead.
                $query = $this->backend
                    ->table($connection, $target->table)
                    ->whereIn($relation->remoteKey[0]->column, array_column($chunk, 0));

                if (null !== $conditions) {
                    // The constraint's conditions form one group, so that an OR among them cannot escape the key.
                    $query = $query->where(static fn(): QueryBuilder => $conditions);
                }

                $rows = $plan->apply($query)->select(...$target->columnNames())->get();

                foreach ($this->loader->load($target, $rows, $timeZone) as $index => $entity) {
                    $values = [];

                    foreach ($relation->remoteKey as $column) {
                        $values[] = ColumnValues::toCriterion(
                            $column,
                            ColumnValues::toProperty($column, $rows[$index][$column->column], $timeZone),
                            $timeZone,
                        );
                    }

                    $related[IdentityKey::ofTuple($values) ?? ''][] = $entity;
                    $loaded[spl_object_id($entity)] = $entity;
                }
            }

            foreach ($owners as [$entity, $key]) {
                $matches = null === $key ? [] : $related[$key] ?? [];
                $relation->property->setValue($entity, RelationKind::HasMany === $relation->kind
                    ? $matches
                    : $matches[0] ?? null);
            }

            $children = EagerRelations::merge($node->children, $plan->relations);

            if ([] !== $children) {
                $this->load($target, array_values($loaded), $children);
            }
        }
    }
}
