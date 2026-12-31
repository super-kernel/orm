<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Integration;

use Error;
use RuntimeException;
use SuperKernel\Mysql\Exception\MysqlQueryException;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Orm\EntityManager;
use SuperKernel\Orm\EntityQuery;
use SuperKernel\Orm\Exception\EntityMappingException;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;
use SuperKernel\Orm\Exception\InvalidEntityQueryException;
use SuperKernel\Orm\Exception\OrmExceptionInterface;
use SuperKernel\Orm\Tests\Fixture\Entity\Author;
use SuperKernel\Orm\Tests\Fixture\Entity\AuthorProfile;
use SuperKernel\Orm\Tests\Fixture\Entity\Book;
use SuperKernel\Orm\Tests\Fixture\Entity\Chapter;
use SuperKernel\Orm\Tests\Fixture\Entity\Member;
use SuperKernel\Orm\Tests\Support\EntityTestCase;
use Throwable;

use function array_map;
use function count;
use function range;

/** Covers eager loading of BelongsTo, HasOne, and HasMany relations, and how writes treat a loaded relation. */
final class RelationTest extends EntityTestCase
{
    /** @throws Throwable When a statement or the pool fails */
    public function testLoadsEachKindOfRelationWithOneStatementEach(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            self::seed($mysql);
            $selects = self::selects($mysql);
            $books = $entities->from(Book::class)->with('author')->orderBy('id')->get();

            // The books, then the authors of their distinct keys.
            self::assertSame($selects + 2, self::selects($mysql));
            self::assertSame('Ada', $books[0]->author?->name);
            self::assertSame($books[0]->author, $books[1]->author);
            self::assertSame('Grace', $books[2]->author?->name);
            self::assertNull($books[3]->author);
            self::assertTrue($entities->isLoaded($books[3], 'author'));
            self::assertFalse($entities->isLoaded($books[0], 'chapters'));

            // A related entity is the coroutine's entity of its row.
            $selects = self::selects($mysql);

            self::assertSame($books[0]->author, $entities->find(Author::class, 1));
            self::assertSame($selects, self::selects($mysql));

            $authors = $entities->from(Author::class)
                ->with([
                    'books' => static fn(EntityQuery $query): EntityQuery => $query->orderByDesc('id'),
                ], 'profile')
                ->orderBy('id')
                ->get();

            self::assertSame($selects + 3, self::selects($mysql));
            self::assertSame([
                $books[1],
                $books[0],
            ], $authors[0]->books);
            self::assertSame([
                $books[2],
            ], $authors[1]->books);
            self::assertSame([], $authors[2]->books);
            self::assertSame('Analyst', $authors[0]->profile?->bio);
            self::assertSame('Admiral', $authors[1]->profile?->bio);
            self::assertNull($authors[2]->profile);

            // A relation by an owner key other than the id.
            $profiles = $entities->from(AuthorProfile::class)->with('author')->orderBy('id')->get();

            self::assertSame($authors[0], $profiles[0]->author);
            self::assertSame($authors[1], $profiles[1]->author);

            // An unloaded relation stays an uninitialized property.
            try {
                self::fail('An unloaded relation must not hold ' . count($books[0]->chapters) . ' chapters.');
            } catch (Error $error) {
                self::assertStringContainsString('must not be accessed before initialization', $error->getMessage());
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testLoadsNestedPathsWithConstraintsGroupedUnderTheKey(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            self::seed($mysql);
            $selects = self::selects($mysql);
            [$ada] = $entities->from(Author::class)
                ->where('id', 1)
                ->with('books.chapters.book', [
                    'books'          => static fn(EntityQuery $query): EntityQuery => $query->orderBy('id'),
                    'books.chapters' => static fn(EntityQuery $query): EntityQuery => $query->orderByDesc('id'),
                ])
                ->get();

            // One statement for each level of the path.
            self::assertSame($selects + 4, self::selects($mysql));
            self::assertSame([
                'Notes',
                'Sketch',
            ], array_map(static fn(Book $book): string => $book->title, $ada->books));
            self::assertSame([
                'Two',
                'One',
            ], array_map(static fn(Chapter $chapter): string => $chapter->title, $ada->books[0]->chapters));
            self::assertSame([], $ada->books[1]->chapters);
            self::assertSame($ada->books[0], $ada->books[0]->chapters[0]->book());
            self::assertFalse($entities->isLoaded($ada->books[0], 'author'));

            // An OR in the constraint stays inside its group: Grace's books are "Compiler" alone, and Ada's "Notes" is
            // not read at all, so finding it afterwards reads its row.
            $entities->clear();
            [$grace] = $entities->from(Author::class)
                ->where('id', 2)
                ->with([
                    'books' => static fn(EntityQuery $query): EntityQuery => $query
                        ->where('title', 'Compiler')
                        ->orWhere('title', 'Notes')
                        ->with('chapters'),
                ])
                ->get();

            self::assertSame([
                'Compiler',
            ], array_map(static fn(Book $book): string => $book->title, $grace->books));
            self::assertSame([
                'Intro',
            ], array_map(static fn(Chapter $chapter): string => $chapter->title, $grace->books[0]->chapters));

            $selects = self::selects($mysql);
            $entities->find(Book::class, 1);

            self::assertSame($selects + 1, self::selects($mysql));
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testLoadsRelationsOfEntitiesThatWereRead(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            self::seed($mysql);
            $compiler = $entities->findOrFail(Book::class, 3);
            $entities->load($compiler, 'author');

            self::assertSame('Grace', $compiler->author?->name);

            $ada = $entities->findOrFail(Author::class, 1);
            $entities->load([
                $ada,
                $entities->findOrFail(Author::class, 3),
            ], 'books');

            self::assertCount(2, $ada->books);

            // Every load sets the relation again from the rows that match now; the entities stay the same objects.
            $notes = $entities->findOrFail(Book::class, 1);
            $mysql->get()->execute("INSERT INTO books (author_id, title) VALUES (1, 'Letters')");
            $entities->load($ada, [
                'books' => static fn(EntityQuery $query): EntityQuery => $query->orderBy('id'),
            ]);

            self::assertSame($notes, $ada->books[0]);
            self::assertSame('Letters', $ada->books[2]->title);

            $selects = self::selects($mysql);
            $entities->load([]);
            $entities->load($ada);

            self::assertSame($selects, self::selects($mysql));

            $first = $entities->from(Book::class)->with('author')->where('id', 4)->firstOrFail();
            $page = $entities->from(Book::class)->with('author')->orderBy('id')->paginate(2, 2);

            self::assertTrue($entities->isLoaded($first, 'author'));
            self::assertNull($first->author);
            self::assertSame($compiler, $page->items[0]);
            self::assertSame('Grace', $page->items[0]->author?->name);

            try {
                $entities->load([
                    $ada,
                    $compiler,
                ], 'books');
                self::fail('Entities of two classes must be refused.');
            } catch (OrmExceptionInterface $exception) {
                self::assertInstanceOf(InvalidEntityArgumentException::class, $exception);
                self::assertSame(
                    'load() takes entities of one class; ' . Author::class . ' and ' . Book::class . ' were given.',
                    $exception->getMessage(),
                );
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testRefusesWhatALoadCannotDo(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            self::seed($mysql);
            $authors = $entities->from(Author::class);
            $refusals = [
                [
                    static fn(): EntityQuery => $authors->with('name'),
                    EntityMappingException::class,
                    Author::class . ' maps no relation to a property named name.',
                ],
                [
                    static fn(): EntityQuery => $authors->with('books.nope'),
                    EntityMappingException::class,
                    Book::class . ' maps no relation to a property named nope.',
                ],
                [
                    static fn(): EntityQuery => $authors->with([
                        'books' => 'chapters',
                    ]),
                    InvalidEntityArgumentException::class,
                    'with() and load() take relation paths, or arrays that key a constraint Closure by its path.',
                ],
                [
                    static fn(): array => $authors->with([
                        'books' => static fn(): string => 'books',
                    ])->get(),
                    InvalidEntityArgumentException::class,
                    'A relation constraint must return the query that it built.',
                ],
                [
                    static fn(): array => $authors->with([
                        'books' => static fn(): EntityQuery => $entities->from(Member::class),
                    ])->get(),
                    InvalidEntityArgumentException::class,
                    'The constraint of ' . Author::class . '::$books must return a query of ' . Book::class . '.',
                ],
                [
                    static fn(): array => $authors->with([
                        'books' => static fn(EntityQuery $query): EntityQuery => $query->limit(1),
                    ])->get(),
                    InvalidEntityQueryException::class,
                    'A relation constraint cannot limit or offset the related entities, which would count across'
                    . ' every owner.',
                ],
                [
                    static fn() => $entities->load(
                        $entities->query(Chapter::class, 'SELECT id, title FROM chapters'),
                        'book',
                    ),
                    EntityMappingException::class,
                    Chapter::class . '::$bookId must be initialized to load ' . Chapter::class . '::$book.',
                ],
            ];

            foreach ($refusals as [$call, $class, $message]) {
                try {
                    $call();
                    self::fail('The load must refuse: ' . $message);
                } catch (OrmExceptionInterface $exception) {
                    self::assertInstanceOf($class, $exception);
                    self::assertSame($message, $exception->getMessage());
                }
            }

            // What a constraint throws, and what running a statement raises, pass unchanged.
            $failure = new RuntimeException('constraint failed');

            try {
                $authors->with([
                    'books' => static fn(): never => throw $failure,
                ])->get();
                self::fail('The constraint must throw.');
            } catch (RuntimeException $exception) {
                self::assertSame($failure, $exception);
            }

            $mysql->get()->execute('DROP TABLE chapters');

            try {
                $entities->from(Book::class)->with('chapters')->get();
                self::fail('A statement on a missing table must fail.');
            } catch (Throwable $exception) {
                self::assertSame(MysqlQueryException::class, $exception::class);
                self::assertNotInstanceOf(OrmExceptionInterface::class, $exception);
            }
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testLoadsTheKeysOfManyOwnersInChunks(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            $database = $mysql->get();
            $database->table('authors')->insert(array_map(static fn(int $index): array => [
                'name' => 'Author ' . $index,
            ], range(1, 1001)));
            $database->execute(
                'INSERT INTO books (author_id, title) SELECT id, CONCAT(\'Book of \', name) FROM authors',
            );
            $selects = self::selects($mysql);
            $books = $entities->from(Book::class)->with('author')->orderBy('id')->get();

            // The books, then the authors in a chunk of 1000 keys and one of the last key.
            self::assertSame($selects + 3, self::selects($mysql));
            self::assertCount(1001, $books);
            self::assertSame('Author 1', $books[0]->author?->name);
            self::assertSame('Author 1001', $books[1000]->author?->name);
        });
    }

    /** @throws Throwable When a statement or the pool fails */
    public function testWritesKeepABelongsToTrueToItsForeignKey(): void
    {
        $this->withEntities(static function (EntityManager $entities, MysqlFactory $mysql): void {
            self::seed($mysql);
            [$notes, $sketch, $compiler] = $entities->from(Book::class)->with('author')->orderBy('id')->get();
            $ada = $notes->author;
            $grace = $compiler->author;
            self::assertInstanceOf(Author::class, $ada);
            self::assertInstanceOf(Author::class, $grace);

            // A write that changes the foreign key leaves a relation that it no longer names unloaded.
            $notes->authorId = 2;
            $entities->save($notes);

            self::assertFalse($entities->isLoaded($notes, 'author'));
            self::assertSame(2, $mysql->get()->scalar('SELECT author_id FROM books WHERE id = 1'));

            // A relation set to the entity that the new key names stays.
            $sketch->authorId = 2;
            $sketch->author = $grace;
            $entities->save($sketch);

            self::assertSame($grace, $sketch->author);

            // A relation writes no column, so one changed without its key is refused before any statement.
            $compiler->author = $ada;
            $updates = self::updates($mysql);

            foreach ([
                static fn() => $entities->save($compiler),
                static function () use ($entities, $compiler): void {
                    $compiler->title = 'Compilers';
                    $entities->update($compiler);
                },
            ] as $write) {
                try {
                    $write();
                    self::fail('A relation that its foreign key does not name must be refused.');
                } catch (OrmExceptionInterface $exception) {
                    self::assertInstanceOf(InvalidEntityArgumentException::class, $exception);
                    self::assertSame(
                        Book::class . '::$author holds a related entity, or null, that ' . Book::class . '::$authorId'
                        . ' does not name; a relation writes no column, so set the foreign key to change it.',
                        $exception->getMessage(),
                    );
                }
            }

            self::assertSame($updates, self::updates($mysql));

            // Null names no entity: a key set to null leaves the relation unloaded, and a null relation suits it.
            $compiler->author = $grace;
            $compiler->authorId = null;
            $entities->save($compiler);

            self::assertFalse($entities->isLoaded($compiler, 'author'));

            $compiler->author = null;
            $compiler->title = 'Compiler';
            $entities->save($compiler);

            self::assertNull($compiler->author);

            // An insert writes every key, so a relation that its key does not name is unloaded after it.
            $draft = new Book();
            $draft->title = 'Draft';
            $draft->authorId = 2;
            $draft->author = $ada;
            $entities->insert($draft);

            self::assertFalse($entities->isLoaded($draft, 'author'));

            $letters = new Book();
            $letters->title = 'Letters';
            $letters->authorId = 2;
            $letters->author = $grace;
            $entities->save($letters);

            self::assertSame($grace, $letters->author);

            // refresh() reads the key again and unloads a relation that it no longer names.
            $mysql->get()->execute('UPDATE books SET author_id = 1 WHERE id = ' . $letters->id);
            $entities->refresh($sketch);

            self::assertSame($grace, $sketch->author);

            $entities->refresh($letters);

            self::assertFalse($entities->isLoaded($letters, 'author'));

            // A private relation is unloaded too, and a HasMany of the written entity is left as it was.
            $entities->load($grace, 'books');
            $chapter = $entities->from(Chapter::class)->with('book')->where('id', 3)->firstOrFail();
            $chapter->bookId = 1;
            $grace->name = 'Grace Hopper';
            $entities->save($chapter);
            $entities->save($grace);

            self::assertFalse($entities->isLoaded($chapter, 'book'));
            self::assertTrue($entities->isLoaded($grace, 'books'));
        });
    }

    /**
     * Ada wrote "Notes", with two chapters, and "Sketch"; Grace wrote "Compiler", with one; Edsger has no book and no
     * profile code; "Anonymous" has no author.
     *
     * @throws Throwable When a statement fails
     */
    private static function seed(MysqlFactory $mysql): void
    {
        $database = $mysql->get();
        $database->execute(
            "INSERT INTO authors (id, name, code) VALUES (1, 'Ada', 'ADA'), (2, 'Grace', 'GRC'), (3, 'Edsger', NULL)",
        );
        $database->execute("INSERT INTO books (id, author_id, title, published) VALUES (1, 1, 'Notes', 1),"
            . " (2, 1, 'Sketch', 0), (3, 2, 'Compiler', 1), (4, NULL, 'Anonymous', 0)");
        $database->execute("INSERT INTO chapters (id, book_id, title) VALUES (1, 1, 'One'), (2, 1, 'Two'),"
            . " (3, 3, 'Intro')");
        $database->execute(
            "INSERT INTO author_profiles (author_code, bio) VALUES ('ADA', 'Analyst'), ('GRC', 'Admiral')",
        );
    }
}
