<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Mapping;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use ReflectionAttribute;
use ReflectionException;
use ReflectionNamedType;
use ReflectionProperty;
use SuperKernel\Contract\ReflectorInterface;
use SuperKernel\Orm\Attribute\BelongsTo;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\CreatedAt;
use SuperKernel\Orm\Attribute\HasMany;
use SuperKernel\Orm\Attribute\HasOne;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Attribute\UpdatedAt;
use SuperKernel\Orm\Constants\ColumnType;
use SuperKernel\Orm\Constants\RelationKind;
use SuperKernel\Orm\Contract\ColumnTypeInterface;
use SuperKernel\Orm\Exception\EntityMappingException;

use function count;
use function get_debug_type;
use function is_a;
use function is_subclass_of;
use function preg_match;
use function sprintf;

/**
 * Reads the mapping of an entity class from its attributes once, when the class is first used, and resolves each of
 * its relations against the related entity once, when the relation is first used.
 *
 * @internal
 */
final class EntityMetadataRegistry
{
    /**
     * The characters of a name that MySQL takes without quotes, which the query builder accepts; a table may name its
     * schema before a dot.
     */
    private const string NAME = '[A-Za-z0-9_$\x{80}-\x{10FFFF}]+';

    /** A table name, optionally after its schema and a dot */
    private const string QUALIFIED_NAME_PATTERN = '/^(?:' . self::NAME . '\.)?' . self::NAME . '\z/u';

    /** One name without a schema, as a column takes */
    private const string NAME_PATTERN = '/^' . self::NAME . '\z/u';

    /** @var array<class-string, EntityMetadata> */
    private array $metadata = [];

    /** @var array<class-string, array<string, RelationMetadata>> */
    private array $relations = [];

    /** @param ContainerInterface $container Creates the classes that columns name as their type */
    public function __construct(
        private readonly ReflectorInterface $reflector,
        private readonly ContainerInterface $container,
    )
    {
    }

    /**
     * @param class-string $class
     *
     * @throws EntityMappingException When the class is not an entity or its mapping is invalid
     */
    public function get(string $class): EntityMetadata
    {
        if (isset($this->metadata[$class])) {
            return $this->metadata[$class];
        }

        try {
            $metadata = $this->read($class);
        } catch (ReflectionException $exception) {
            throw new EntityMappingException(sprintf(
                '%s is not an entity: %s',
                $class,
                $exception->getMessage(),
            ), 0, $exception);
        } catch (InvalidArgumentException $exception) {
            // The mapping attributes check their arguments when they are created.
            throw new EntityMappingException(sprintf(
                '%s declares a mapping attribute with an invalid argument: %s',
                $class,
                $exception->getMessage(),
            ), 0, $exception);
        }

        return $this->metadata[$class] = $metadata;
    }

    /**
     * Resolve a relation of the entity: its related entity, and the columns that join them, which must hold the same
     * column type, and not JSON, so that their values compare without conversion.
     *
     * @throws EntityMappingException When the entity declares no relation in the property, the related class is no
     *                                valid entity, or a key names no column or the keys do not hold one column type
     */
    public function relation(EntityMetadata $metadata, string $property): RelationMetadata
    {
        $class = $metadata->class->getName();

        if (isset($this->relations[$class][$property])) {
            return $this->relations[$class][$property];
        }

        $declaration = $metadata->relations[$property] ?? throw new EntityMappingException(sprintf(
            '%s maps no relation to a property named %s.',
            $class,
            $property,
        ));
        $location = $class . '::$' . $property;

        try {
            $target = $this->get($declaration->target);
        } catch (EntityMappingException $exception) {
            throw new EntityMappingException(sprintf(
                '%s relates to %s, which is no valid entity: %s',
                $location,
                $declaration->target,
                $exception->getMessage(),
            ), 0, $exception);
        }

        // The foreign key lies on the declaring entity of a BelongsTo, and on the related entity otherwise.
        [$owner, $child] = RelationKind::BelongsTo === $declaration->kind ? [
            $target,
            $metadata,
        ] : [
            $metadata,
            $target,
        ];
        $foreignKey = $child->columns[$declaration->foreignKey] ?? throw new EntityMappingException(sprintf(
            '%s names the foreign key %s, which %s maps to no column.',
            $location,
            $declaration->foreignKey,
            $child->class->getName(),
        ));
        $ownerKey = null === $declaration->ownerKey
            ? $owner->id
            : $owner->columns[$declaration->ownerKey] ?? throw new EntityMappingException(sprintf(
                '%s names the owner key %s, which %s maps to no column.',
                $location,
                $declaration->ownerKey,
                $owner->class->getName(),
            ));

        if (
            ColumnType::Json === $foreignKey->type
            || $foreignKey->type !== $ownerKey->type
            || $foreignKey->enum !== $ownerKey->enum
            || get_debug_type($foreignKey->converter) !== get_debug_type($ownerKey->converter)
        ) {
            throw new EntityMappingException(sprintf(
                '%s joins %s to %s, which must hold the same column type, and not JSON.',
                $location,
                $child->class->getName() . '::$' . $foreignKey->property->getName(),
                $owner->class->getName() . '::$' . $ownerKey->property->getName(),
            ));
        }

        [$local, $remote] = RelationKind::BelongsTo === $declaration->kind ? [
            $foreignKey,
            $ownerKey,
        ] : [
            $ownerKey,
            $foreignKey,
        ];

        return $this->relations[$class][$property] = new RelationMetadata(
            $declaration->kind,
            $declaration->property,
            $target,
            [
                $local,
            ],
            [
                $remote,
            ],
        );
    }

    /**
     * @param class-string $class
     *
     * @throws EntityMappingException When the class is not an entity or its mapping is invalid
     * @throws ReflectionException    When the class does not exist
     */
    private function read(string $class): EntityMetadata
    {
        $reflection = $this->reflector->reflectClass($class);
        /** @var list<ReflectionAttribute<Table>> $tables */
        $tables = $reflection->getAttributes(Table::class);

        if ([] === $tables) {
            throw new EntityMappingException(sprintf('%s is not an entity: it declares no %s.', $class, Table::class));
        }

        if ($reflection->isAbstract() || $reflection->isInterface() || $reflection->isEnum()) {
            throw new EntityMappingException(sprintf('%s must be a concrete class to be an entity.', $class));
        }

        $table = $tables[0]->newInstance();

        if (1 !== preg_match(self::QUALIFIED_NAME_PATTERN, $table->name)) {
            throw new EntityMappingException(sprintf(
                '%s maps the table "%s", which is no plain name: use letters, digits, _, and $, with the schema'
                . ' before a dot if needed.',
                $class,
                $table->name,
            ));
        }

        $columns = [];
        $relations = [];
        $names = [];
        $id = null;
        $generated = false;
        $timestamps = [
            CreatedAt::class => null,
            UpdatedAt::class => null,
        ];

        foreach ($reflection->getProperties() as $property) {
            /** @var list<ReflectionAttribute<Column>> $columnAttributes */
            $columnAttributes = $property->getAttributes(Column::class);
            /** @var list<ReflectionAttribute<Id>> $idAttributes */
            $idAttributes = $property->getAttributes(Id::class);
            $location = $class . '::$' . $property->getName();

            $timestampAttributes = [
                ...$property->getAttributes(CreatedAt::class),
                ...$property->getAttributes(UpdatedAt::class),
            ];
            $relationAttributes = [
                ...$property->getAttributes(BelongsTo::class),
                ...$property->getAttributes(HasOne::class),
                ...$property->getAttributes(HasMany::class),
            ];

            if ([] !== $relationAttributes) {
                if ([] !== $columnAttributes || [] !== $idAttributes || [] !== $timestampAttributes) {
                    throw new EntityMappingException(sprintf(
                        '%s is a relation and cannot also be a column.',
                        $location,
                    ));
                }

                $relations[$property->getName()] = $this->declaration($property, $relationAttributes, $location);

                continue;
            }

            if ([] === $columnAttributes) {
                if ([] !== $idAttributes) {
                    throw new EntityMappingException(sprintf('%s marks an id without a column.', $location));
                }

                if ([] !== $timestampAttributes) {
                    throw new EntityMappingException(sprintf('%s marks a timestamp without a column.', $location));
                }

                continue;
            }

            $column = $this->column($property, $columnAttributes[0]->newInstance(), $location);

            foreach ($timestampAttributes as $timestampAttribute) {
                $kind = $timestampAttribute->getName();

                if (null !== $timestamps[$kind]) {
                    throw new EntityMappingException(sprintf('%s marks more than one %s.', $class, $kind));
                }

                if (ColumnType::DateTime !== $column->type || null !== $column->converter || [] !== $idAttributes) {
                    throw new EntityMappingException(sprintf(
                        '%s is a timestamp, which must be a DateTimeImmutable or DateTimeInterface column and no id.',
                        $location,
                    ));
                }

                if (UpdatedAt::class === $kind && $property->isReadOnly()) {
                    throw new EntityMappingException(sprintf(
                        '%s is an UpdatedAt, which every update sets, so it cannot be readonly.',
                        $location,
                    ));
                }

                $timestamps[$kind] = $column;
            }

            if (isset($names[$column->column])) {
                throw new EntityMappingException(sprintf('%s maps the column %s twice.', $class, $column->column));
            }

            $names[$column->column] = true;

            if ([] !== $idAttributes) {
                if (null !== $id) {
                    throw new EntityMappingException(sprintf('%s marks more than one id.', $class));
                }

                $id = $column;
                $generated = $idAttributes[0]->newInstance()->generated;

                if ($generated && ColumnType::Integer !== $column->type && ColumnType::String !== $column->type) {
                    throw new EntityMappingException(sprintf(
                        '%s is a generated id, which must be an int or a string.',
                        $location,
                    ));
                }

                // save() inserts an entity whose generated id is null or not initialized, and updates any other.
                if ($generated && $property->hasDefaultValue() && null !== $property->getDefaultValue()) {
                    throw new EntityMappingException(sprintf(
                        '%s is a generated id, which must default to null or have no default.',
                        $location,
                    ));
                }
            }

            $columns[$property->getName()] = $column;
        }

        if (null === $id) {
            throw new EntityMappingException(sprintf('%s marks no column as its id.', $class));
        }

        return new EntityMetadata(
            $reflection,
            $table->name,
            $table->connection,
            $id,
            $generated,
            $columns,
            $timestamps[CreatedAt::class],
            $timestamps[UpdatedAt::class],
            $relations,
        );
    }

    /**
     * Read the relation that a property declares. A relation stays uninitialized until a load sets it, so its property
     * declares no default and is not readonly; it holds a list of the related entities, or one of them or null.
     *
     * @param non-empty-list<ReflectionAttribute<BelongsTo|HasOne|HasMany>> $attributes
     *
     * @throws EntityMappingException When the property cannot hold the relation
     */
    private function declaration(ReflectionProperty $property, array $attributes, string $location): RelationDeclaration
    {
        if (1 < count($attributes)) {
            throw new EntityMappingException(sprintf('%s declares more than one relation.', $location));
        }

        if ($property->isStatic()) {
            throw new EntityMappingException(sprintf('%s is static and cannot be a relation.', $location));
        }

        if ($property->isReadOnly()) {
            throw new EntityMappingException(sprintf(
                '%s is a relation, which every load that asks for it sets, so it cannot be readonly.',
                $location,
            ));
        }

        $attribute = $attributes[0]->newInstance();
        $kind = match (true) {
            $attribute instanceof BelongsTo => RelationKind::BelongsTo,
            $attribute instanceof HasOne    => RelationKind::HasOne,
            default                         => RelationKind::HasMany,
        };
        $type = $property->getType();

        if (RelationKind::HasMany === $kind) {
            if (!$type instanceof ReflectionNamedType || 'array' !== $type->getName() || $type->allowsNull()) {
                throw new EntityMappingException(sprintf(
                    '%s is a HasMany relation, which must be typed array.',
                    $location,
                ));
            }
        } elseif (
            !$type instanceof ReflectionNamedType
            || $type->isBuiltin()
            || !$type->allowsNull()
            || !is_a($attribute->target, $type->getName(), true)
        ) {
            throw new EntityMappingException(sprintf(
                '%s relates to one %s, so it must be typed ?%s, or nullable with a class or interface of it.',
                $location,
                $attribute->target,
                $attribute->target,
            ));
        }

        if ($property->hasDefaultValue()) {
            throw new EntityMappingException(sprintf(
                '%s is a relation, which stays uninitialized until it is loaded, so it declares no default.',
                $location,
            ));
        }

        return new RelationDeclaration(
            $kind,
            $property,
            $attribute->target,
            $attribute->foreignKey,
            $attribute->ownerKey,
        );
    }

    /**
     * An enum type reaches reflectEnum() only as a backed enum that exists, so reflecting it cannot fail.
     *
     * @throws EntityMappingException When the property cannot be a column
     *
     * @noinspection PhpUnhandledExceptionInspection
     * @noinspection PhpDocMissingThrowsInspection
     */
    private function column(ReflectionProperty $property, Column $attribute, string $location): ColumnMetadata
    {
        if ($property->isStatic()) {
            throw new EntityMappingException(sprintf('%s is static and cannot be a column.', $location));
        }

        $name = $attribute->name ?? $property->getName();

        if (1 !== preg_match(self::NAME_PATTERN, $name)) {
            throw new EntityMappingException(sprintf(
                '%s maps the column "%s", which is no plain name: use letters, digits, _, and $.',
                $location,
                $name,
            ));
        }

        $type = $property->getType();

        if (null !== $attribute->type) {
            try {
                $converter = $this->container->get($attribute->type);
            } catch (ContainerExceptionInterface $exception) {
                throw new EntityMappingException(sprintf(
                    '%s names the column type %s, which the container cannot create: %s',
                    $location,
                    $attribute->type,
                    $exception->getMessage(),
                ), 0, $exception);
            }

            if (!$converter instanceof ColumnTypeInterface) {
                throw new EntityMappingException(sprintf(
                    '%s names the column type %s, which does not implement %s.',
                    $location,
                    $attribute->type,
                    ColumnTypeInterface::class,
                ));
            }

            return new ColumnMetadata(
                $property,
                $name,
                ColumnType::Custom,
                $type?->allowsNull() ?? true,
                converter: $converter,
            );
        }

        if (!$type instanceof ReflectionNamedType) {
            throw new EntityMappingException(sprintf('%s needs one declared type to be a column.', $location));
        }

        $typeName = $type->getName();
        $columnType = match ($typeName) {
            'int'                                              => ColumnType::Integer,
            'float'                                            => ColumnType::Float,
            'string'                                           => ColumnType::String,
            'bool'                                             => ColumnType::Boolean,
            'array'                                            => ColumnType::Json,
            DateTimeImmutable::class, DateTimeInterface::class => ColumnType::DateTime,
            default                                            => is_subclass_of($typeName, BackedEnum::class)
                ? ColumnType::Enum
                : throw new EntityMappingException(sprintf(
                    '%s has the type %s, which a column cannot hold; use int, float, string, bool, array,'
                    . ' DateTimeImmutable, or a backed enum.',
                    $location,
                    $typeName,
                )),
        };
        $enum = null;
        $integerEnum = false;

        if (ColumnType::Enum === $columnType) {
            /** @var class-string<BackedEnum> $typeName */
            $enum = $typeName;
            $integerEnum = 'int' === $this->reflector->reflectEnum($typeName)->getBackingType()?->getName();
        }

        return new ColumnMetadata(
            $property,
            $name,
            $columnType,
            $type->allowsNull(),
            $enum,
            $integerEnum,
        );
    }
}
