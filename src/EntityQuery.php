<?php

declare(strict_types=1);

namespace SuperKernel\Orm;

use Closure;
use DateTimeZone;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Query\QueryBuilder;
use SuperKernel\Orm\Backend\QueryErrors;
use SuperKernel\Orm\Exception\ConditionCallbackException;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\EntityNotFoundException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\InvalidEntityQueryException;
use SuperKernel\Orm\Mapping\ColumnValues;
use SuperKernel\Orm\Mapping\Criteria;
use SuperKernel\Orm\Mapping\EntityMetadata;
use SuperKernel\Orm\Persistence\EntityLoader;
use SuperKernel\Orm\Query\RowRange;
use Throwable;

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
 * @template T of object
 */
final readonly class EntityQuery
{
    /** @internal The entity manager creates the query with its table's query on the coroutine's database. */
    public function __construct(
        private EntityMetadata $metadata,
        private QueryBuilder   $query,
        private EntityLoader   $loader,
        private DateTimeZone   $timeZone,
        private RowRange       $range = new RowRange(),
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
        $timeZone = $this->timeZone;

        if ($property instanceof Closure) {
            return new self($metadata, QueryErrors::group(fn(): QueryBuilder => $this->query->where(
                static function (QueryBuilder $group) use ($property, $metadata, $loader, $timeZone): QueryBuilder {
                    try {
                        $built = $property(new self($metadata, $group, $loader, $timeZone));

                        return $built instanceof self ? $built->query : throw new InvalidEntityArgumentException(
                            'A condition callback must return the query that it built.',
                        );
                    } catch (Throwable $exception) {
                        // The builder would take an argument error for its own; the carrier passes it unchanged.
                        throw new ConditionCallbackException($exception);
                    }
                },
            )), $loader, $timeZone, $this->range);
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
        ), $loader, $timeZone, $this->range);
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
        $timeZone = $this->timeZone;

        if ($property instanceof Closure) {
            return new self($metadata, QueryErrors::group(fn(): QueryBuilder => $this->query->orWhere(
                static function (QueryBuilder $group) use ($property, $metadata, $loader, $timeZone): QueryBuilder {
                    try {
                        $built = $property(new self($metadata, $group, $loader, $timeZone));

                        return $built instanceof self ? $built->query : throw new InvalidEntityArgumentException(
                            'A condition callback must return the query that it built.',
                        );
                    } catch (Throwable $exception) {
                        // The builder would take an argument error for its own; the carrier passes it unchanged.
                        throw new ConditionCallbackException($exception);
                    }
                },
            )), $loader, $timeZone, $this->range);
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
        ), $loader, $timeZone, $this->range);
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
            $this->timeZone,
            $this->range,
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
            $this->timeZone,
            $this->range,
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
            $this->timeZone,
            $this->range,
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
            $this->timeZone,
            $this->range,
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
            $this->timeZone,
            $this->range,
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
            $this->timeZone,
            $this->range,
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
        ), $this->loader, $this->timeZone, $this->range);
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
            $this->timeZone,
            $this->range,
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
            $this->timeZone,
            $this->range,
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

        return new self(
            $this->metadata,
            QueryErrors::translate(fn(): QueryBuilder => $this->query->orderBy($column, $direction)),
            $this->loader,
            $this->timeZone,
            $this->range,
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
            $this->query->orderByDesc($column),
            $this->loader,
            $this->timeZone,
            $this->range,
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
        return new self(
            $this->metadata,
            QueryErrors::translate(fn(): QueryBuilder => $this->query->limit($limit)),
            $this->loader,
            $this->timeZone,
            $this->range->withLimit($limit),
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
        return new self(
            $this->metadata,
            QueryErrors::translate(fn(): QueryBuilder => $this->query->offset($offset)),
            $this->loader,
            $this->timeZone,
            $this->range->withOffset($offset),
        );
    }

    /**
     * Lock the rows read until the transaction ends, with FOR UPDATE.
     *
     * @return self<T>
     */
    public function lockForUpdate(): self
    {
        return new self($this->metadata, $this->query->lockForUpdate(), $this->loader, $this->timeZone, $this->range);
    }

    /**
     * Let other transactions read but not change the rows read until the transaction ends, with FOR SHARE.
     *
     * @return self<T>
     */
    public function sharedLock(): self
    {
        return new self($this->metadata, $this->query->sharedLock(), $this->loader, $this->timeZone, $this->range);
    }

    /**
     * @return list<T> Every matching entity
     *
     * @throws InvalidEntityQueryException When an offset has no limit
     * @throws EntityMappingException      When a row cannot be hydrated
     * @throws MysqlQueryException         When the statement fails or takes longer than its timeout
     * @throws Throwable                   When acquiring or using the database fails, as in another coroutine than the
     *                                     one that built the query, which passes unchanged
     */
    public function get(): array
    {
        $this->range->assertReadable();

        /* @var list<T> */
        return $this->loader->load(
            $this->metadata,
            $this->query->select(...$this->metadata->columnNames())->get(),
            $this->timeZone,
        );
    }

    /**
     * @return T|null The first matching entity, or null when none matches
     *
     * @throws EntityMappingException When the row cannot be hydrated
     * @throws MysqlQueryException    When the statement fails or takes longer than its timeout
     * @throws Throwable              When acquiring or using the database fails, as in another coroutine than the
     *                                one that built the query, which passes unchanged
     */
    public function first(): ?object
    {
        $row = $this->query->select(...$this->metadata->columnNames())->first();

        /* @var T|null */
        return null === $row ? null : $this->loader->load($this->metadata, [
            $row,
        ], $this->timeZone)[0];
    }

    /**
     * @return T The first matching entity
     *
     * @throws EntityNotFoundException When none matches
     * @throws EntityMappingException  When the row cannot be hydrated
     * @throws MysqlQueryException     When the statement fails or takes longer than its timeout
     * @throws Throwable               When acquiring or using the database fails, as in another coroutine than the
     *                                 one that built the query, which passes unchanged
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
        $this->range->assertReadable();

        return $this->query->count();
    }

    /**
     * @throws InvalidEntityQueryException When an offset has no limit
     * @throws MysqlQueryException         When the statement fails or takes longer than its timeout
     * @throws Throwable                   When acquiring or using the database fails, as in another coroutine than the
     *                                     one that built the query, which passes unchanged
     */
    public function exists(): bool
    {
        $this->range->assertReadable();

        return $this->query->exists();
    }

    /**
     * Read one page of the entities and count the entities of all pages, in two statements.
     *
     * @param int $perPage The number of entities a page holds, at least 1
     * @param int $page    The page's number, from 1
     *
     * @return Page<T>
     *
     * @throws InvalidEntityArgumentException When the page size or number is below 1
     * @throws InvalidEntityQueryException    When the query has a limit or an offset, which pagination sets
     * @throws EntityMappingException         When a row cannot be hydrated
     * @throws MysqlQueryException            When a statement fails or takes longer than its timeout
     * @throws Throwable                      When acquiring or using the database fails, as in another coroutine
     *                                        than the one that built the query, which passes unchanged
     */
    public function paginate(int $perPage, int $page = 1): Page
    {
        $this->range->assertPaginable($perPage, $page);
        $rows = $this->query->select(...$this->metadata->columnNames())->paginate($perPage, $page);
        /** @var list<T> $items */
        $items = $this->loader->load($this->metadata, $rows->items, $this->timeZone);

        return new Page($items, $rows->total, $rows->perPage, $rows->page);
    }
}
