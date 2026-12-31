<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\OrmExceptionInterface;
use SuperKernel\Orm\Page;
use SuperKernel\Orm\Tests\Fixture\Entity\Setting;

final class PageTest extends TestCase
{
    /** @return iterable<string, array{int, int, int}> */
    public static function lastPages(): iterable
    {
        yield 'no entity' => [
            0,
            10,
            1,
        ];
        yield 'a full last page' => [
            20,
            10,
            2,
        ];
        yield 'a partial last page' => [
            21,
            10,
            3,
        ];
        yield 'fewer entities than a page' => [
            3,
            10,
            1,
        ];
    }

    #[DataProvider('lastPages')]
    public function testCountsTheLastPage(int $total, int $perPage, int $lastPage): void
    {
        self::assertSame($lastPage, new Page([], $total, $perPage, 1)->lastPage());
    }

    public function testKeepsItsEntitiesAndNumbers(): void
    {
        $setting = new Setting();
        $page = new Page([
            $setting,
        ], 11, 5, 3);

        self::assertSame([
            $setting,
        ], $page->items);
        self::assertSame(11, $page->total);
        self::assertSame(5, $page->perPage);
        self::assertSame(3, $page->page);
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function invalidNumbers(): iterable
    {
        yield 'negative total' => [
            -1,
            10,
            1,
        ];
        yield 'empty page' => [
            0,
            0,
            1,
        ];
        yield 'page zero' => [
            0,
            10,
            0,
        ];
    }

    #[DataProvider('invalidNumbers')]
    public function testRejectsInvalidNumbers(int $total, int $perPage, int $page): void
    {
        try {
            new Page([], $total, $perPage, $page);
            self::fail('The page must refuse its numbers.');
        } catch (OrmExceptionInterface $exception) {
            self::assertInstanceOf(InvalidEntityArgumentException::class, $exception);
            self::assertSame(
                'A page needs a total of at least 0, and a page size and number of at least 1.',
                $exception->getMessage(),
            );
        }
    }
}
