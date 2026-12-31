<?php

declare(strict_types=1);

namespace SuperKernel\Orm;

use Closure;
use DateTimeZone;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Query\QueryBuilder;
use SuperKernel\Orm\Backend\QueryErrors;
use SuperKernel\Orm\Constants\RowLock;
use SuperKernel\Orm\Exception\ConditionCallbackException;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\EntityNotFoundException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\InvalidEntityQueryException;
use SuperKernel\Orm\Mapping\ColumnValues;
use SuperKernel\Orm\Mapping\Criteria;
use SuperKernel\Orm\Mapping\EntityMetadata;
use SuperKernel\Orm\Persistence\EntityLoader;
use SuperKernel\Orm\Query\ReadPlan;
use SuperKernel\Orm\Relation\RelationLoader;
use SuperKernel\Orm\Relation\RelationScope;
use Throwable;

use function array_values;
use function func_num_args;
use function sprintf;

/**
 * An immutable query of one entity class that names properties instead of columns and returns entities: every
 * building method returns a new query and leaves this one unchanged.
 *
 * Each value is checked against its column, as an int against an integer column, so that the database compares
 * without converting it; a comparison with null raises InvalidEntityArgumentException, so use whereNull(). A JSON
 * column cannot be compared. The entities come through the coroutine's identity map, so a row already loaded gives the
 * entity as it is; refresh() re-reads one. A query runs on the database of the coroutine that built it, so build it in
 * the coroutine that runs it: elsewhere the database's refusal passes unchanged, as from every other entity operation.
 *
 * with() names relations to load with the entities that the query reads; each runs one more statement for each 1000
 * distinct keys, after the query's own.
 *
 * @template T of object
 */
final readonly class EntityQuery
{
    /**
     * @internal the entity manager creates the query with its table's query on the coroutine's database
     *
     * @param QueryBuilder $query The table's query with the conditions only; the plan orders, limits, and locks it
     */
    public function __construct(
        private EntityMetadata $metadata,
        private QueryBuilder   $query,
        private EntityLoader   $loader,
        private RelationLoader $relations,
        private DateTimeZone   $timeZone,
        private ReadPlan       $plan = new ReadPlan(),
    )
    {
    }

    /**
     * Add a condition after AND: where('name', 'Ada') compares with =, where('points', '>', 10) with the operator, and
     * where(fn (EntityQuery $query) => $query->where(...)->orWhere(...)) adds the conditions that the callback builds
     * as one parenthesized group.
     *
     * @param Closure(self<T>): self<T>|string $property
     *
     * @return self<T>
     *
     * @throws EntityMappingException         When the property is unmapped or a JSON column
     * @throws InvalidEntityArgumentException When the operator or the value is not accepted, or a callback adds no
     *                                        condition or returns no query
     * @throws Throwable                      When a condition callback throws, which passes unchanged
     */
    public function where(Closure|string $property, mixed $operator = null, mixed $value = null): self
    {
        $metadata = $this->metadata;
        $loader = $this->loader;
        $relations = $this->relations;
        $timeZone = $this->timeZone;
        $plan = $this->plan->withCondition();

        if ($property instanceof Closure) {
            return new self($metadata, QueryErrors::group(fn(): QueryBuilder => $this->query->where(
                static function (
                    QueryBuilder $group,
                ) use ($property, $metadata, $loader, $relations, $timeZone): QueryBuilder {
                    try {
                        $built = $property(new self($metadata, $group, $loader, $relations, $timeZone));

                        return $built instanceof self ? $built->query : throw new InvalidEntityArgumentException(
                            'A condition callback must return the query that it built.',
                        );
                    } catch (Throwable $exception) {
                        // The builder would take an argument error for its own; the carrier passes it unchanged.
                        throw new ConditionCallbackException($exception);
                    }
                },
            )), $loader, $relations, $timeZone, $plan);
        }

        [$operator, $value] = 2 === func_num_args() ? [
            '=',
            $operator,
        ] : [
            $operator,
            $value,
        ];
        $column = Criteria::column($metadata, $property);
        $criterion = null === $value ? null : ColumnValues::toCriterion($column, $value, $timeZone);

        return new self($metadata, QueryErrors::translate(
            fn(): QueryBuilder => $this->query->where($column->column, $operator, $criterion),
        ), $loader, $relations, $timeZone, $plan);
    }

    /**
     * Add a condition after OR, in the forms of where().
     *
     * @param Closure(self<T>): self<T>|string $property
     *
     * @return self<T>
     *
     * @throws EntityMappingException         When the property is unmapped or a JSON column
     * @throws InvalidEntityArgumentException When the operator or the value is not accepted, or a callback adds no
     *                                        condition or returns no query
     * @throws Throwable                      When a condition callback throws, which passes unchanged
     */
    public function orWhere(Closure|string $property, mixed $operator = null, mixed $value = null): self
    {
        $metadata = $this->metadata;
        $loader = $this->loader;
        $relations = $this->relations;
        $timeZone = $this->timeZone;
        $plan = $this->plan->withCondition();

        if ($property instanceof Closure) {
            return new self($metadata, QueryErrors::group(fn(): QueryBuilder => $this->query->orWhere(
                static function (
                    QueryBuilder $group,
                ) use ($property, $metadata, $loader, $relations, $timeZone): QueryBuilder {
                    try {
                        $built = $property(new self($metadata, $group, $loader, $relations, $timeZone));

                        return $built instanceof self ? $built->query : throw new InvalidEntityArgumentException(
                            'A condition callback must return the query that it built.',
                        );
                    } catch (Throwable $exception) {
                        // The builder would take an argument error for its own; the carrier passes it unchanged.
                        throw new ConditionCallbackException($exception);
                    }
                },
            )), $loader, $relations, $timeZone, $plan);
        }

        [$operator, $value] = 2 === func_num_args() ? [
            '=',
            $operator,
        ] : [
            $operator,
            $value,
        ];
        $column = Criteria::column($metadata, $property);
        $criterion = null === $value ? null : ColumnValues::toCriterion($column, $value, $timeZone);

        return new self($metadata, QueryErrors::translate(
            fn(): QueryBuilder => $this->query->orWhere($column->column, $operator, $criterion),
        ), $loader, $relations, $timeZone, $plan);
    }

    /**
     * @return self<T>
     *
     * @throws EntityMappingException When the property is unmapped or a JSON column
     */
    public function whereNull(string $property): self
    {
        $column = Criteria::column($this->metadata, $property)->column;

        return new self(
            $this->metadata,
            $this->query->whereNull($column),
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withCondition(),
        );
    }

    /**
     * @return self<T>
     *
     * @throws EntityMappingException When the property is unmapped or a JSON column
     */
    public function whereNotNull(string $property): self
    {
        $column = Criteria::column($this->metadata, $property)->column;

        return new self(
            $this->metadata,
            $this->query->whereNotNull($column),
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withCondition(),
        );
    }

    /**
     * @return self<T>
     *
     * @throws EntityMappingException When the property is unmapped or a JSON column
     */
    public function orWhereNull(string $property): self
    {
        $column = Criteria::column($this->metadata, $property)->column;

        return new self(
            $this->metadata,
            $this->query->orWhereNull($column),
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withCondition(),
        );
    }

    /**
     * @return self<T>
     *
     * @throws EntityMappingException When the property is unmapped or a JSON column
     */
    public function orWhereNotNull(string $property): self
    {
        $column = Criteria::column($this->metadata, $property)->column;

        return new self(
            $this->metadata,
            $this->query->orWhereNotNull($column),
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withCondition(),
        );
    }

    /**
     * Match the rows whose value is one of the values; an empty list matches none.
     *
     * @param list<mixed> $values
     *
     * @return self<T>
     *
     * @throws EntityMappingException         When the property is unmapped or a JSON column
     * @throws InvalidEntityArgumentException When the values are no list, or one is null or does not suit the column
     */
    public function whereIn(string $property, array $values): self
    {
        $column = Criteria::column($this->metadata, $property);
        $criteria = [];

        foreach ($values as $value) {
            $criteria[] = null === $value ? null : ColumnValues::toCriterion($column, $value, $this->timeZone);
        }

        return new self(
            $this->metadata,
            QueryErrors::translate(fn(): QueryBuilder => $this->query->whereIn($column->column, $criteria)),
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withCondition(),
        );
    }

    /**
     * Match the rows whose value is none of the values; an empty list matches all.
     *
     * @param list<mixed> $values
     *
     * @return self<T>
     *
     * @throws EntityMappingException         When the property is unmapped or a JSON column
     * @throws InvalidEntityArgumentException When the values are no list, or one is null or does not suit the column
     */
    public function whereNotIn(string $property, array $values): self
    {
        $column = Criteria::column($this->metadata, $property);
        $criteria = [];

        foreach ($values as $value) {
            $criteria[] = null === $value ? null : ColumnValues::toCriterion($column, $value, $this->timeZone);
        }

        return new self(
            $this->metadata,
            QueryErrors::translate(fn(): QueryBuilder => $this->query->whereNotIn($column->column, $criteria)),
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withCondition(),
        );
    }

    /**
     * Match the rows whose value lies between the two values, both included.
     *
     * @return self<T>
     *
     * @throws EntityMappingException         When the property is unmapped or a JSON column
     * @throws InvalidEntityArgumentException When a value is null or does not suit the column
     */
    public function whereBetween(string $property, mixed $minimum, mixed $maximum): self
    {
        $column = Criteria::column($this->metadata, $property);
        $from = null === $minimum ? null : ColumnValues::toCriterion($column, $minimum, $this->timeZone);
        $to = null === $maximum ? null : ColumnValues::toCriterion($column, $maximum, $this->timeZone);

        return new self($this->metadata, QueryErrors::translate(
            fn(): QueryBuilder => $this->query->whereBetween($column->column, $from, $to),
        ), $this->loader, $this->relations, $this->timeZone, $this->plan->withCondition());
    }

    /**
     * Add SQL text as a condition after AND; it names columns, not properties.
     *
     * @param array<array-key, mixed> $bindings The values of the text's ? placeholders, in order
     *
     * @return self<T>
     *
     * @throws InvalidEntityArgumentException When the bindings are not a list
     */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        return new self(
            $this->metadata,
            QueryErrors::translate(fn(): QueryBuilder => $this->query->whereRaw($sql, $bindings)),
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withCondition(),
        );
    }

    /**
     * Add SQL text as a condition after OR; it names columns, not properties.
     *
     * @param array<array-key, mixed> $bindings The values of the text's ? placeholders, in order
     *
     * @return self<T>
     *
     * @throws InvalidEntityArgumentException When the bindings are not a list
     */
    public function orWhereRaw(string $sql, array $bindings = []): self
    {
        return new self(
            $this->metadata,
            QueryErrors::translate(fn(): QueryBuilder => $this->query->orWhereRaw($sql, $bindings)),
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withCondition(),
        );
    }

    /**
     * @param string $direction ASC or DESC, in any case
     *
     * @return self<T>
     *
     * @throws EntityMappingException         When the property is unmapped
     * @throws InvalidEntityArgumentException When the direction is neither ASC nor DESC
     */
    public function orderBy(string $property, string $direction = 'ASC'): self
    {
        $column = $this->metadata->column($property)->column;
        // The builder checks the direction here; the plan orders the query when it runs.
        QueryErrors::translate(fn(): QueryBuilder => $this->query->orderBy($column, $direction));

        return new self(
            $this->metadata,
            $this->query,
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withOrder($column, $direction),
        );
    }

    /**
     * @return self<T>
     *
     * @throws EntityMappingException When the property is unmapped
     */
    public function orderByDesc(string $property): self
    {
        $column = $this->metadata->column($property)->column;

        return new self(
            $this->metadata,
            $this->query,
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withOrder($column, 'DESC'),
        );
    }

    /**
     * @param int|null $limit The most entities to return; null for no limit
     *
     * @return self<T>
     *
     * @throws InvalidEntityArgumentException When the limit is negative
     */
    public function limit(?int $limit): self
    {
        // The builder checks the limit here; the plan limits the query when it runs.
        QueryErrors::translate(fn(): QueryBuilder => $this->query->limit($limit));

        return new self(
            $this->metadata,
            $this->query,
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withRange($this->plan->range->withLimit($limit)),
        );
    }

    /**
     * @param int|null $offset The number of entities to skip, which needs a limit; null for none
     *
     * @return self<T>
     *
     * @throws InvalidEntityArgumentException When the offset is negative
     */
    public function offset(?int $offset): self
    {
        // The builder checks the offset here; the plan offsets the query when it runs.
        QueryErrors::translate(fn(): QueryBuilder => $this->query->offset($offset));

        return new self(
            $this->metadata,
            $this->query,
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withRange($this->plan->range->withOffset($offset)),
        );
    }

    /**
     * Lock the rows read until the transaction ends, with FOR UPDATE.
     *
     * @return self<T>
     */
    public function lockForUpdate(): self
    {
        return new self(
            $this->metadata,
            $this->query,
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withLock(RowLock::Update),
        );
    }

    /**
     * Let other transactions read but not change the rows read until the transaction ends, with FOR SHARE.
     *
     * @return self<T>
     */
    public function sharedLock(): self
    {
        return new self(
            $this->metadata,
            $this->query,
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withLock(RowLock::Share),
        );
    }

    /**
     * Load relations with the entities that the query reads, named by paths or by arrays that key a constraint by its
     * path: with('posts') sets each entity's posts, with('posts', 'posts.comments') their comments too, and
     * with(['posts' => fn (EntityQuery $query) => $query->where('published', true)->orderBy('id')]) the posts that the
     * constraint's conditions match, in its order. A constraint may add conditions, orders, a lock, and relations of
     * its own, but no limit or offset. A later constraint of a path replaces an earlier one.
     *
     * @param array|string ...$relations Paths, or arrays of paths and of constraint Closures keyed by their path
     *
     * @return self<T>
     *
     * @throws EntityMappingException         When a path names a property that declares no relation, or a relation's
     *                                        mapping is invalid
     * @throws InvalidEntityArgumentException When a relation is neither a path nor a constraint keyed by one
     */
    public function with(string|array ...$relations): self
    {
        return new self(
            $this->metadata,
            $this->query,
            $this->loader,
            $this->relations,
            $this->timeZone,
            $this->plan->withRelations($this->relations->tree(
                $this->metadata,
                $this->plan->relations,
                array_values($relations),
            )),
        );
    }

    /**
     * @internal the relation loader reads a constraint's query through it, so that a constraint applies under the
     *           relation's key condition
     */
    public function relationScope(): RelationScope
    {
        return new RelationScope($this->metadata, $this->plan->filtered ? $this->query : null, $this->plan);
    }

    /**
     * @return list<T> Every matching entity, with the relations that with() names
     *
     * @throws InvalidEntityQueryException    When an offset has no limit, or a relation constraint limits or offsets
     *                                        its query
     * @throws InvalidEntityArgumentException When a relation constraint returns no query of the related class, or a
     *                                        column type refuses a key
     * @throws EntityMappingException         When a row cannot be hydrated, or an entity's key property is not
     *                                        initialized for a relation
     * @throws MysqlQueryException            When a statement fails or takes longer than its timeout
     * @throws Throwable                      When a relation constraint throws, or acquiring or using the database
     *                                        fails, as in another coroutine than the one that built the query, which
     *                                        passes unchanged
     */
    public function get(): array
    {
        $this->plan->range->assertReadable();
        $entities = $this->loader->load(
            $this->metadata,
            $this->plan->apply($this->query)->select(...$this->metadata->columnNames())->get(),
            $this->timeZone,
        );
        $this->relations->load($this->metadata, $entities, $this->plan->relations);

        /* @var list<T> */
        return $entities;
    }

    /**
     * @return T|null The first matching entity, with the relations that with() names, or null when none matches
     *
     * @throws InvalidEntityQueryException    When a relation constraint limits or offsets its query
     * @throws InvalidEntityArgumentException When a relation constraint returns no query of the related class, or a
     *                                        column type refuses a key
     * @throws EntityMappingException         When the row cannot be hydrated, or the entity's key property is not
     *                                        initialized for a relation
     * @throws MysqlQueryException            When a statement fails or takes longer than its timeout
     * @throws Throwable                      When a relation constraint throws, or acquiring or using the database
     *                                        fails, as in another coroutine than the one that built the query, which
     *                                        passes unchanged
     */
    public function first(): ?object
    {
        $row = $this->plan->apply($this->query)->select(...$this->metadata->columnNames())->first();
        $entities = null === $row ? [] : $this->loader->load($this->metadata, [
            $row,
        ], $this->timeZone);
        $this->relations->load($this->metadata, $entities, $this->plan->relations);

        /* @var T|null */
        return $entities[0] ?? null;
    }

    /**
     * @return T The first matching entity, with the relations that with() names
     *
     * @throws EntityNotFoundException        When none matches
     * @throws InvalidEntityQueryException    When a relation constraint limits or offsets its query
     * @throws InvalidEntityArgumentException When a relation constraint returns no query of the related class, or a
     *                                        column type refuses a key
     * @throws EntityMappingException         When the row cannot be hydrated, or the entity's key property is not
     *                                        initialized for a relation
     * @throws MysqlQueryException            When a statement fails or takes longer than its timeout
     * @throws Throwable                      When a relation constraint throws, or acquiring or using the database
     *                                        fails, as in another coroutine than the one that built the query, which
     *                                        passes unchanged
     */
    public function firstOrFail(): object
    {
        return $this->first() ?? throw new EntityNotFoundException(sprintf(
            'No %s matches the query.',
            $this->metadata->class->getName(),
        ));
    }

    /**
     * @return int The number of matching rows
     *
     * @throws InvalidEntityQueryException When an offset has no limit
     * @throws MysqlQueryException         When the statement fails or takes longer than its timeout
     * @throws Throwable                   When acquiring or using the database fails, as in another coroutine than the
     *                                     one that built the query, which passes unchanged
     */
    public function count(): int
    {
        $this->plan->range->assertReadable();

        return $this->plan->apply($this->query)->count();
    }

    /**
     * @throws InvalidEntityQueryException When an offset has no limit
     * @throws MysqlQueryException         When the statement fails or takes longer than its timeout
     * @throws Throwable                   When acquiring or using the database fails, as in another coroutine than the
     *                                     one that built the query, which passes unchanged
     */
    public function exists(): bool
    {
        $this->plan->range->assertReadable();

        return $this->plan->apply($this->query)->exists();
    }

    /**
     * Read one page of the entities and count the entities of all pages, in two statements, then load the relations
     * that with() names for the page's entities.
     *
     * @param int $perPage The number of entities a page holds, at least 1
     * @param int $page    The page's number, from 1
     *
     * @return Page<T>
     *
     * @throws InvalidEntityArgumentException When the page size or number is below 1, a relation constraint returns no
     *                                        query of the related class, or a column type refuses a key
     * @throws InvalidEntityQueryException    When the query has a limit or an offset, which pagination sets, or a
     *                                        relation constraint limits or offsets its query
     * @throws EntityMappingException         When a row cannot be hydrated, or an entity's key property is not
     *                                        initialized for a relation
     * @throws MysqlQueryException            When a statement fails or takes longer than its timeout
     * @throws Throwable                      When a relation constraint throws, or acquiring or using the database
     *                                        fails, as in another coroutine than the one that built the query, which
     *                                        passes unchanged
     */
    public function paginate(int $perPage, int $page = 1): Page
    {
        $this->plan->range->assertPaginable($perPage, $page);
        $rows = $this->plan->apply($this->query)->select(...$this->metadata->columnNames())->paginate($perPage, $page);
        /** @var list<T> $items */
        $items = $this->loader->load($this->metadata, $rows->items, $this->timeZone);
        $this->relations->load($this->metadata, $items, $this->plan->relations);

        return new Page($items, $rows->total, $rows->perPage, $rows->page);
    }
}
