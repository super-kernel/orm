<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Mapping;

use DateTimeZone;
use SuperKernel\Mysql\Query\QueryBuilder;
use SuperKernel\Orm\Constants\ColumnType;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;

use function array_is_list;
use function is_array;
use function sprintf;

/**
 * Adds property criteria to the query of an entity's table: equality, IS NULL, or IN for a list.
 *
 * @internal
 */
final class Criteria
{
    /**
     * PHP stores a numeric string key as an int, so each key is cast back to the name that was given, which then
     * names no property.
     *
     * @param array<string, mixed> $criteria Values keyed by property name
     * @param DateTimeZone         $timeZone The zone of the entity's database
     *
     * @throws EntityMappingException         When a criterion names an unmapped or a JSON property
     * @throws InvalidEntityArgumentException When an IN criterion is not a list, or a value does not suit its column
     *
     * @noinspection PhpCastIsUnnecessaryInspection
     */
    public static function apply(
        EntityMetadata $metadata,
        QueryBuilder   $query,
        array          $criteria,
        DateTimeZone   $timeZone,
    ): QueryBuilder
    {
        foreach ($criteria as $property => $value) {
            $column = self::column($metadata, (string) $property);
            $name = $column->column;

            if (null === $value) {
                $query = $query->whereNull($name);

                continue;
            }

            if (!is_array($value)) {
                $query = $query->where($name, ColumnValues::toCriterion($column, $value, $timeZone));

                continue;
            }

            if (!array_is_list($value)) {
                throw new InvalidEntityArgumentException(sprintf('The IN criterion for %s must be a list.', $property));
            }

            // IN never matches NULL, so a null in the list becomes an IS NULL alternative.
            $items = [];
            $null = false;

            foreach ($value as $item) {
                if (null === $item) {
                    $null = true;
                } else {
                    $items[] = ColumnValues::toCriterion($column, $item, $timeZone);
                }
            }

            $query = match (true) {
                [] === $items && !$null => $query->whereRaw('FALSE'),
                [] === $items           => $query->whereNull($name),
                !$null                  => $query->whereIn($name, $items),
                default                 => $query->where(
                    static fn(QueryBuilder $group): QueryBuilder => $group->whereIn($name, $items)->orWhereNull($name),
                ),
            };
        }

        return $query;
    }

    /**
     * @return ColumnMetadata The column of a property that a query may compare
     *
     * @throws EntityMappingException When the property is unmapped or a JSON column
     */
    public static function column(EntityMetadata $metadata, string $property): ColumnMetadata
    {
        $column = $metadata->column($property);

        if (ColumnType::Json === $column->type) {
            throw new EntityMappingException(sprintf(
                'The JSON column %s cannot be a criterion; select it with SQL instead.',
                $column->column,
            ));
        }

        return $column;
    }
}
