<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Relation;

use DateTimeZone;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Mapping\ColumnMetadata;
use SuperKernel\Orm\Mapping\ColumnValues;

use function array_keys;

/**
 * Reads the values of a relation key from an entity, as the columns that they are compared with take them.
 *
 * @internal
 */
final class RelationKeys
{
    /**
     * The entity is an instance of the class that declares the properties, so reading them cannot fail.
     *
     * @param non-empty-list<ColumnMetadata> $properties The key columns whose properties hold the values
     * @param non-empty-list<ColumnMetadata> $columns    The columns that compare the values, paired in order
     * @param DateTimeZone                   $timeZone   The zone of the database of the compared columns
     *
     * @return list<mixed>|null The values to bind, one for each column, or null when a property is not initialized or
     *                          null
     *
     * @throws InvalidEntityArgumentException When a column type refuses a value
     *
     * @noinspection PhpUnhandledExceptionInspection
     * @noinspection PhpDocMissingThrowsInspection
     */
    public static function criteria(array $properties, array $columns, object $entity, DateTimeZone $timeZone): ?array
    {
        $criteria = [];

        foreach (array_keys($properties) as $index) {
            $property = $properties[$index]->property;
            $value = $property->isInitialized($entity) ? $property->getValue($entity) : null;

            if (null === $value) {
                return null;
            }

            $criteria[] = ColumnValues::toCriterion($columns[$index], $value, $timeZone);
        }

        return $criteria;
    }
}
