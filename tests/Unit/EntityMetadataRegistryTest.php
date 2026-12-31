<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use ReflectionException;
use SuperKernel\Orm\Attribute\CreatedAt;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Constants\ColumnType;
use SuperKernel\Orm\Constants\RelationKind;
use SuperKernel\Orm\Contract\ColumnTypeInterface;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Mapping\EntityMetadataRegistry;
use SuperKernel\Orm\Tests\Fixture\Entity\Account;
use SuperKernel\Orm\Tests\Fixture\Entity\ArchivedNote;
use SuperKernel\Orm\Tests\Fixture\Entity\Author;
use SuperKernel\Orm\Tests\Fixture\Entity\AuthorProfile;
use SuperKernel\Orm\Tests\Fixture\Entity\Book;
use SuperKernel\Orm\Tests\Fixture\Entity\Chapter;
use SuperKernel\Orm\Tests\Fixture\Entity\Member;
use SuperKernel\Orm\Tests\Fixture\Entity\MemberLevel;
use SuperKernel\Orm\Tests\Fixture\Entity\MemberStatus;
use SuperKernel\Orm\Tests\Fixture\Entity\Setting;
use SuperKernel\Orm\Tests\Fixture\Mapping\AbstractEntity;
use SuperKernel\Orm\Tests\Fixture\Mapping\ColumnTypeWithoutInterface;
use SuperKernel\Orm\Tests\Fixture\Mapping\DuplicateColumn;
use SuperKernel\Orm\Tests\Fixture\Mapping\EmptyTableName;
use SuperKernel\Orm\Tests\Fixture\Mapping\EntityWithoutId;
use SuperKernel\Orm\Tests\Fixture\Mapping\EntityWithTwoIds;
use SuperKernel\Orm\Tests\Fixture\Mapping\ForeignKeyWithoutColumn;
use SuperKernel\Orm\Tests\Fixture\Mapping\GeneratedFloatId;
use SuperKernel\Orm\Tests\Fixture\Mapping\GeneratedIdWithDefault;
use SuperKernel\Orm\Tests\Fixture\Mapping\HasManyAsObject;
use SuperKernel\Orm\Tests\Fixture\Mapping\HasOneOfAnotherClass;
use SuperKernel\Orm\Tests\Fixture\Mapping\IdWithoutColumn;
use SuperKernel\Orm\Tests\Fixture\Mapping\InterfaceTypedDate;
use SuperKernel\Orm\Tests\Fixture\Mapping\KeysOfTwoTypes;
use SuperKernel\Orm\Tests\Fixture\Mapping\MissingColumnType;
use SuperKernel\Orm\Tests\Fixture\Mapping\NotAnEntity;
use SuperKernel\Orm\Tests\Fixture\Mapping\NotNullBelongsTo;
use SuperKernel\Orm\Tests\Fixture\Mapping\OwnerKeyWithoutColumn;
use SuperKernel\Orm\Tests\Fixture\Mapping\PlainNameColumn;
use SuperKernel\Orm\Tests\Fixture\Mapping\PlainNameTable;
use SuperKernel\Orm\Tests\Fixture\Mapping\ReadonlyRelation;
use SuperKernel\Orm\Tests\Fixture\Mapping\ReadonlyUpdatedAt;
use SuperKernel\Orm\Tests\Fixture\Mapping\RelationAsColumn;
use SuperKernel\Orm\Tests\Fixture\Mapping\RelationToNonEntity;
use SuperKernel\Orm\Tests\Fixture\Mapping\RelationWithDefault;
use SuperKernel\Orm\Tests\Fixture\Mapping\SchemaTable;
use SuperKernel\Orm\Tests\Fixture\Mapping\StaticColumn;
use SuperKernel\Orm\Tests\Fixture\Mapping\StaticRelation;
use SuperKernel\Orm\Tests\Fixture\Mapping\StringTimestamp;
use SuperKernel\Orm\Tests\Fixture\Mapping\TimestampWithoutColumn;
use SuperKernel\Orm\Tests\Fixture\Mapping\TwoCreatedAt;
use SuperKernel\Orm\Tests\Fixture\Mapping\TwoRelations;
use SuperKernel\Orm\Tests\Fixture\Mapping\UnionColumnType;
use SuperKernel\Orm\Tests\Fixture\Mapping\UnsupportedColumnType;
use SuperKernel\Orm\Tests\Fixture\Type\MoneyType;
use SuperKernel\Reflector\Reflector;
use SuperKernel\Testing\TestContainer;
use Throwable;

use function array_keys;
use function array_map;

final class EntityMetadataRegistryTest extends TestCase
{
    /** @throws ReflectionException When the test container cannot be created */
    public function testReadsTheTableColumnsAndIdOfAnEntity(): void
    {
        $registry = new EntityMetadataRegistry(new Reflector(), TestContainer::create([]));
        $metadata = $registry->get(Member::class);

        self::assertSame($metadata, $registry->get(Member::class), 'A class is read once.');
        self::assertSame(Member::class, $metadata->class->getName());
        self::assertSame('members', $metadata->table);
        self::assertNull($metadata->connection);
        self::assertTrue($metadata->generated);
        self::assertSame($metadata->columns['id'], $metadata->id);
        self::assertSame([
            'id',
            'name',
            'points',
            'admin',
            'joinedAt',
            'status',
            'level',
            'tags',
        ], array_keys($metadata->columns));
        self::assertSame([
            'id'       => 'id',
            'name'     => 'name',
            'points'   => 'score',
            'admin'    => 'admin',
            'joinedAt' => 'joined_at',
            'status'   => 'status',
            'level'    => 'level',
            'tags'     => 'tags',
        ], array_map(static fn($column): string => $column->column, $metadata->columns));
        self::assertSame([
            'id'       => ColumnType::Integer,
            'name'     => ColumnType::String,
            'points'   => ColumnType::Float,
            'admin'    => ColumnType::Boolean,
            'joinedAt' => ColumnType::DateTime,
            'status'   => ColumnType::Enum,
            'level'    => ColumnType::Enum,
            'tags'     => ColumnType::Json,
        ], array_map(static fn($column): ColumnType => $column->type, $metadata->columns));
        self::assertTrue($metadata->column('points')->nullable);
        self::assertFalse($metadata->column('name')->nullable);
        self::assertSame(MemberStatus::class, $metadata->column('status')->enum);
        self::assertFalse($metadata->column('status')->integerEnum);
        self::assertSame(MemberLevel::class, $metadata->column('level')->enum);
        self::assertTrue($metadata->column('level')->integerEnum);
    }

    /** @throws ReflectionException When the test container cannot be created */
    public function testReadsTheConfigurationItemAndAnIdThatMysqlDoesNotGenerate(): void
    {
        $registry = new EntityMetadataRegistry(new Reflector(), TestContainer::create([]));
        $note = $registry->get(ArchivedNote::class);
        $setting = $registry->get(Setting::class);

        self::assertSame('archive', $note->connection);
        self::assertTrue($note->generated);
        self::assertFalse($setting->generated);
        self::assertSame('setting_key', $setting->id->column);
        self::assertSame(ColumnType::String, $setting->id->type);
    }

    /** @throws ReflectionException When the test container cannot be created */
    public function testMapsADateTimeInterfaceProperty(): void
    {
        $column = new EntityMetadataRegistry(
            new Reflector(),
            TestContainer::create([]),
        )->get(InterfaceTypedDate::class)->column('happenedAt');

        self::assertSame(ColumnType::DateTime, $column->type);
        self::assertSame('happened_at', $column->column);
    }

    /** @throws ReflectionException When the test container cannot be created */
    public function testAnUnmappedPropertyIsNotAColumn(): void
    {
        $metadata = new EntityMetadataRegistry(new Reflector(), TestContainer::create([]))->get(Member::class);

        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs(Member::class . ' maps no column to a property named unmapped.');

        $metadata->column('unmapped');
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function invalidMappings(): iterable
    {
        yield 'no table' => [
            NotAnEntity::class,
            NotAnEntity::class . ' is not an entity: it declares no ' . Table::class . '.',
        ];
        yield 'abstract class' => [
            AbstractEntity::class,
            AbstractEntity::class . ' must be a concrete class to be an entity.',
        ];
        yield 'no id' => [
            EntityWithoutId::class,
            EntityWithoutId::class . ' marks no column as its id.',
        ];
        yield 'two ids' => [
            EntityWithTwoIds::class,
            EntityWithTwoIds::class . ' marks more than one id.',
        ];
        yield 'id without a column' => [
            IdWithoutColumn::class,
            IdWithoutColumn::class . '::$id marks an id without a column.',
        ];
        yield 'unsupported type' => [
            UnsupportedColumnType::class,
            UnsupportedColumnType::class . '::$changedAt has the type DateTime, which a column cannot hold; use int,'
            . ' float, string, bool, array, DateTimeImmutable, or a backed enum.',
        ];
        yield 'union type' => [
            UnionColumnType::class,
            UnionColumnType::class . '::$reference needs one declared type to be a column.',
        ];
        yield 'static property' => [
            StaticColumn::class,
            StaticColumn::class . '::$shared is static and cannot be a column.',
        ];
        yield 'duplicate column' => [
            DuplicateColumn::class,
            DuplicateColumn::class . ' maps the column name twice.',
        ];
        yield 'generated float id' => [
            GeneratedFloatId::class,
            GeneratedFloatId::class . '::$id is a generated id, which must be an int or a string.',
        ];
        yield 'invalid attribute argument' => [
            EmptyTableName::class,
            EmptyTableName::class . ' declares a mapping attribute with an invalid argument: Table name must be'
            . ' non-empty and contain no NUL bytes.',
        ];
        yield 'table that is no plain name' => [
            PlainNameTable::class,
            PlainNameTable::class . ' maps the table "order-lines", which is no plain name: use letters, digits, _, and'
            . ' $, with the schema before a dot if needed.',
        ];
        yield 'column that is no plain name' => [
            PlainNameColumn::class,
            PlainNameColumn::class . '::$firstName maps the column "first name", which is no plain name: use letters,'
            . ' digits, _, and $.',
        ];
        yield 'column type without the interface' => [
            ColumnTypeWithoutInterface::class,
            ColumnTypeWithoutInterface::class . '::$value names the column type stdClass, which does not implement '
            . ColumnTypeInterface::class . '.',
        ];
        yield 'timestamp without a column' => [
            TimestampWithoutColumn::class,
            TimestampWithoutColumn::class . '::$createdAt marks a timestamp without a column.',
        ];
        yield 'timestamp that is no date' => [
            StringTimestamp::class,
            StringTimestamp::class . '::$updatedAt is a timestamp, which must be a DateTimeImmutable or'
            . ' DateTimeInterface column and no id.',
        ];
        yield 'readonly UpdatedAt' => [
            ReadonlyUpdatedAt::class,
            ReadonlyUpdatedAt::class . '::$updatedAt is an UpdatedAt, which every update sets, so it cannot be'
            . ' readonly.',
        ];
        yield 'two CreatedAt' => [
            TwoCreatedAt::class,
            TwoCreatedAt::class . ' marks more than one ' . CreatedAt::class . '.',
        ];
        yield 'generated id with a default' => [
            GeneratedIdWithDefault::class,
            GeneratedIdWithDefault::class . '::$id is a generated id, which must default to null or have no default.',
        ];
        yield 'relation that is a column too' => [
            RelationAsColumn::class,
            RelationAsColumn::class . '::$author is a relation and cannot also be a column.',
        ];
        yield 'two relations in one property' => [
            TwoRelations::class,
            TwoRelations::class . '::$author declares more than one relation.',
        ];
        yield 'static relation' => [
            StaticRelation::class,
            StaticRelation::class . '::$books is static and cannot be a relation.',
        ];
        yield 'readonly relation' => [
            ReadonlyRelation::class,
            ReadonlyRelation::class . '::$books is a relation, which every load that asks for it sets, so it cannot be'
            . ' readonly.',
        ];
        yield 'relation with a default' => [
            RelationWithDefault::class,
            RelationWithDefault::class . '::$books is a relation, which stays uninitialized until it is loaded, so it'
            . ' declares no default.',
        ];
        yield 'HasMany that is no array' => [
            HasManyAsObject::class,
            HasManyAsObject::class . '::$books is a HasMany relation, which must be typed array.',
        ];
        yield 'BelongsTo that is not nullable' => [
            NotNullBelongsTo::class,
            NotNullBelongsTo::class . '::$author relates to one ' . Author::class . ', so it must be typed ?'
            . Author::class . ', or nullable with a class or interface of it.',
        ];
        yield 'HasOne of another class' => [
            HasOneOfAnotherClass::class,
            HasOneOfAnotherClass::class . '::$book relates to one ' . Book::class . ', so it must be typed ?'
            . Book::class . ', or nullable with a class or interface of it.',
        ];
    }

    /** @return iterable<string, array{class-string, string, string}> */
    public static function invalidRelations(): iterable
    {
        yield 'unknown property' => [
            Author::class,
            'name',
            Author::class . ' maps no relation to a property named name.',
        ];
        yield 'target that is no entity' => [
            RelationToNonEntity::class,
            'owner',
            RelationToNonEntity::class . '::$owner relates to ' . NotAnEntity::class . ', which is no valid entity: '
            . NotAnEntity::class . ' is not an entity: it declares no ' . Table::class . '.',
        ];
        yield 'foreign key without a column' => [
            ForeignKeyWithoutColumn::class,
            'books',
            ForeignKeyWithoutColumn::class . '::$books names the foreign key author, which ' . Book::class
            . ' maps to no column.',
        ];
        yield 'owner key without a column' => [
            OwnerKeyWithoutColumn::class,
            'author',
            OwnerKeyWithoutColumn::class . '::$author names the owner key books, which ' . Author::class
            . ' maps to no column.',
        ];
        yield 'keys of two column types' => [
            KeysOfTwoTypes::class,
            'books',
            KeysOfTwoTypes::class . '::$books joins ' . Book::class . '::$authorId to ' . KeysOfTwoTypes::class
            . '::$code, which must hold the same column type, and not JSON.',
        ];
    }

    /**
     * A relation's keys are resolved when it is first used, so the entity's own mapping is valid.
     *
     * @param class-string $class
     *
     * @throws ReflectionException When the test container cannot be created
     */
    #[DataProvider('invalidRelations')]
    public function testRejectsAnInvalidRelationWhenItIsFirstUsed(
        string $class,
        string $property,
        string $message,
    ): void
    {
        $registry = new EntityMetadataRegistry(new Reflector(), TestContainer::create([]));
        $metadata = $registry->get($class);

        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs($message);

        $registry->relation($metadata, $property);
    }

    /** @throws Throwable When reading the mapping fails otherwise */
    public function testResolvesTheKeysOfEachKindOfRelation(): void
    {
        $registry = new EntityMetadataRegistry(new Reflector(), TestContainer::create([]));
        $author = $registry->get(Author::class);
        $book = $registry->get(Book::class);
        $profile = $registry->get(AuthorProfile::class);

        self::assertSame([
            'books',
            'profile',
        ], array_keys($author->relations));
        self::assertNull($author->relations['books']->ownerKey);
        self::assertSame([
            'id',
            'name',
            'code',
        ], $author->columnNames());

        $belongsTo = $registry->relation($book, 'author');

        self::assertSame(RelationKind::BelongsTo, $belongsTo->kind);
        self::assertSame($author, $belongsTo->target);
        self::assertSame([
            $book->column('authorId'),
        ], $belongsTo->localKey);
        self::assertSame([
            $author->id,
        ], $belongsTo->remoteKey);
        self::assertSame($belongsTo, $registry->relation($book, 'author'));

        $hasMany = $registry->relation($author, 'books');

        self::assertSame(RelationKind::HasMany, $hasMany->kind);
        self::assertSame([
            $author->id,
        ], $hasMany->localKey);
        self::assertSame([
            $book->column('authorId'),
        ], $hasMany->remoteKey);

        $hasOne = $registry->relation($author, 'profile');

        self::assertSame(RelationKind::HasOne, $hasOne->kind);
        self::assertSame([
            $author->column('code'),
        ], $hasOne->localKey);
        self::assertSame([
            $profile->column('authorCode'),
        ], $hasOne->remoteKey);
        self::assertSame([
            $author->column('code'),
        ], $registry->relation($profile, 'author')->remoteKey);
        self::assertSame('book', $registry->relation($registry->get(Chapter::class), 'book')->property->getName());
    }

    /** @throws Throwable When reading the mapping fails otherwise */
    public function testReadsASchemaTableColumnTypesAndTimestamps(): void
    {
        $registry = new EntityMetadataRegistry(new Reflector(), TestContainer::create([]));

        self::assertSame('archive.entities', $registry->get(SchemaTable::class)->table);

        $account = $registry->get(Account::class);
        $balance = $account->column('balance');

        self::assertSame(ColumnType::Custom, $balance->type);
        self::assertInstanceOf(MoneyType::class, $balance->converter);
        self::assertTrue($balance->nullable);
        self::assertSame($account->column('createdAt'), $account->createdAt);
        self::assertSame($account->column('updatedAt'), $account->updatedAt);
        self::assertSame([
            'id',
            'owner',
            'balance',
            'created_at',
            'updated_at',
        ], $account->columnNames());
    }

    /** @throws Throwable When reading the mapping fails otherwise */
    public function testRejectsAColumnTypeThatTheContainerCannotCreate(): void
    {
        try {
            new EntityMetadataRegistry(new Reflector(), TestContainer::create([]))->get(MissingColumnType::class);
            self::fail('A column type that does not exist must be refused.');
        } catch (EntityMappingException $exception) {
            self::assertStringStartsWith(
                MissingColumnType::class . '::$value names the column type'
                . ' SuperKernel\\Orm\\Tests\\Fixture\\Type\\AbsentType, which the container cannot create: ',
                $exception->getMessage(),
            );
            self::assertInstanceOf(ContainerExceptionInterface::class, $exception->getPrevious());
        }
    }

    /**
     * @param class-string $class
     *
     * @throws ReflectionException When the test container cannot be created
     */
    #[DataProvider('invalidMappings')]
    public function testRejectsAnInvalidMapping(string $class, string $message): void
    {
        $this->expectException(EntityMappingException::class);
        $this->expectExceptionMessageIs($message);

        new EntityMetadataRegistry(new Reflector(), TestContainer::create([]))->get($class);
    }

    /** @throws ReflectionException When the test container cannot be created */
    public function testRejectsAClassThatDoesNotExist(): void
    {
        $class = 'SuperKernel\Orm\Tests\Fixture\Mapping\Missing';

        try {
            new EntityMetadataRegistry(new Reflector(), TestContainer::create([]))->get($class);
            self::fail('A class that does not exist is not an entity.');
        } catch (EntityMappingException $exception) {
            self::assertSame(
                $class . ' is not an entity: Class "' . $class . '" does not exist',
                $exception->getMessage(),
            );
            self::assertInstanceOf(ReflectionException::class, $exception->getPrevious());
        }
    }
}
