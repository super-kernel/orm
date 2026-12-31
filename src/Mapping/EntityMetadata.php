<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Mapping;

use ReflectionClass;
use SuperKernel\Orm\Exception\EntityMappingException;

use function sprintf;

/**
 * Maps one entity class to its table, its configuration item, its columns, and the relations that it declares.
 *
 * @internal
 */
final readonly class EntityMetadata
{
    /**
     * @param ReflectionClass<object>            $class
     * @param string|null                        $connection The configuration item; null selects the default
     * @param bool                               $generated  Whether MySQL generates the id of an inserted row
     * @param array<string, ColumnMetadata>      $columns    Every column, the id included, keyed by property name
     * @param ColumnMetadata|null                $createdAt  The column that #[CreatedAt] marks
     * @param ColumnMetadata|null                $updatedAt  The column that #[UpdatedAt] marks
     * @param array<string, RelationDeclaration> $relations  Every relation, keyed by property name
     */
    public function __construct(
        public ReflectionClass $class,
        public string          $table,
        public ?string         $connection,
        public ColumnMetadata  $id,
        public bool            $generated,
        public array           $columns,
        public ?ColumnMetadata $createdAt = null,
        public ?ColumnMetadata $updatedAt = null,
        public array           $relations = [],
    )
    {
    }

    /** @return list<string> The names of every column, the id included */
    public function columnNames(): array
    {
        $names = [];

        foreach ($this->columns as $column) {
            $names[] = $column->column;
        }

        return $names;
    }

    /** @throws EntityMappingException When the entity maps no column to the property */
    public function column(string $property): ColumnMetadata
    {
        return $this->columns[$property] ?? throw new EntityMappingException(sprintf(
            '%s maps no column to a property named %s.',
            $this->class->getName(),
            $property,
        ));
    }
}
