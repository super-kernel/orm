<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Unit;

use Attribute;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use SuperKernel\Orm\Attribute\BelongsTo;
use SuperKernel\Orm\Attribute\Column;
use SuperKernel\Orm\Attribute\CreatedAt;
use SuperKernel\Orm\Attribute\HasMany;
use SuperKernel\Orm\Attribute\HasOne;
use SuperKernel\Orm\Attribute\Id;
use SuperKernel\Orm\Attribute\Table;
use SuperKernel\Orm\Attribute\UpdatedAt;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\OrmExceptionInterface;
use SuperKernel\Orm\Tests\Fixture\Entity\Account;
use SuperKernel\Orm\Tests\Fixture\Entity\Author;
use SuperKernel\Orm\Tests\Fixture\Entity\Book;
use SuperKernel\Orm\Tests\Fixture\Type\MoneyType;
use Throwable;

final class AttributeTest extends TestCase
{
    /** @return iterable<string, array{Closure(): object, string}> */
    public static function invalidArguments(): iterable
    {
        yield 'empty table' => [
            static fn(): Table => new Table(''),
            'Table name must be non-empty and contain no NUL bytes.',
        ];
        yield 'table with a NUL byte' => [
            static fn(): Table => new Table("members\0"),
            'Table name must be non-empty and contain no NUL bytes.',
        ];
        yield 'empty connection' => [
            static fn(): Table => new Table('members', ''),
            'Table connection must be non-empty and contain no NUL bytes when provided.',
        ];
        yield 'empty column' => [
            static fn(): Column => new Column(''),
            'Column name must be non-empty and contain no NUL bytes when provided.',
        ];
        yield 'relation without a target' => [
            static fn(): BelongsTo => new BelongsTo('', 'authorId'),
            'A relation must name its target class and its foreign key, and a given owner key must not be empty.',
        ];
        yield 'relation without a foreign key' => [
            static fn(): HasOne => new HasOne(Book::class, ''),
            'A relation must name its target class and its foreign key, and a given owner key must not be empty.',
        ];
        yield 'relation with an empty owner key' => [
            static fn(): HasMany => new HasMany(Book::class, 'authorId', ''),
            'A relation must name its target class and its foreign key, and a given owner key must not be empty.',
        ];
    }

    /** @param Closure(): object $create */
    #[DataProvider('invalidArguments')]
    public function testRejectsAnInvalidArgument(Closure $create, string $message): void
    {
        try {
            $create();
            self::fail('The attribute must refuse: ' . $message);
        } catch (Throwable $exception) {
            self::assertInstanceOf(OrmExceptionInterface::class, $exception);
            self::assertInstanceOf(InvalidEntityArgumentException::class, $exception);
            self::assertSame($message, $exception->getMessage());
        }
    }

    public function testKeepsTheirArguments(): void
    {
        $table = new Table('archived_notes', 'archive');

        self::assertSame('archived_notes', $table->name);
        self::assertSame('archive', $table->connection);
        self::assertNull(new Table('members')->connection);
        self::assertNull(new Column()->name);
        self::assertSame('joined_at', new Column('joined_at')->name);
        self::assertTrue(new Id()->generated);
        self::assertFalse(new Id(generated: false)->generated);
        self::assertNull(new Column('balance')->type);
        self::assertSame(MoneyType::class, new Column(type: MoneyType::class)->type);

        foreach ([
            new BelongsTo(Author::class, 'authorId', 'code'),
            new HasOne(Author::class, 'authorId', 'code'),
            new HasMany(Author::class, 'authorId', 'code'),
        ] as $relation) {
            self::assertSame(Author::class, $relation->target);
            self::assertSame('authorId', $relation->foreignKey);
            self::assertSame('code', $relation->ownerKey);
        }

        self::assertNull(new HasMany(Book::class, foreignKey: 'authorId')->ownerKey);
    }

    /** @throws ReflectionException When a class cannot be reflected */
    public function testRelationAttributesMarkOneProperty(): void
    {
        foreach ([
            BelongsTo::class,
            HasOne::class,
            HasMany::class,
        ] as $class) {
            $attribute = new ReflectionClass($class)->getAttributes(Attribute::class)[0]->newInstance();

            self::assertSame(Attribute::TARGET_PROPERTY, $attribute->flags);
        }
    }

    /** @throws ReflectionException When a class cannot be reflected */
    public function testTimestampAttributesMarkOneProperty(): void
    {
        foreach ([
            CreatedAt::class,
            UpdatedAt::class,
        ] as $class) {
            $attribute = new ReflectionClass($class)->getAttributes(Attribute::class)[0]->newInstance();

            self::assertSame(Attribute::TARGET_PROPERTY, $attribute->flags);
        }

        $account = new ReflectionClass(Account::class);

        self::assertCount(1, $account->getProperty('createdAt')->getAttributes(CreatedAt::class));
        self::assertCount(1, $account->getProperty('updatedAt')->getAttributes(UpdatedAt::class));
    }
}
