<?php

declare(strict_types=1);

namespace Crab\Tide\Tests;

use Crab\Tide\Model;
use Crab\Tide\Table;
use Crab\Tide\Tests\Support\Book;
use Crab\Tide\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

abstract class KeptBook extends Model
{
    public int $id;
    public private(set) int $votes = 7;
    public protected(set) ?string $secret = 'none';
}

#[Table('tide_books')]
final class InheritingBook extends KeptBook
{
    public string $title = 'untitled';
}

/**
 * What a query works out once and uses for each of its rows.
 */
final class HydrationTest extends DatabaseTestCase
{
    #[DataProvider('drivers')]
    public function testEveryRowLeavesOutTheDefaultsOfAParentClassToo(string $driver): void
    {
        $this->start($driver);
        $books = InheritingBook::query()->select('title')->orderBy('id')->limit(3)->get();
        self::assertSame('[{"id":1,"title":"Alpha"},{"id":2,"title":"Beta"},{"id":3,"title":"Gamma"}]', json_encode(
            $books,
            JSON_THROW_ON_ERROR,
        ));
        foreach ($books as $book) {
            self::assertFalse(new \ReflectionProperty(KeptBook::class, 'votes')->isInitialized($book));
            self::assertFalse(new \ReflectionProperty(KeptBook::class, 'secret')->isInitialized($book));
        }

        $whole = InheritingBook::query()->findOrFail(2);
        self::assertSame(
            '{"id":2,"votes":2,"secret":"hidden","title":"Beta"}',
            json_encode($whole, JSON_THROW_ON_ERROR),
            'A parent class comes first, in the order it declares.',
        );
        self::assertSame(7, new InheritingBook()->votes, 'A new model still has its defaults.');
    }

    #[DataProvider('drivers')]
    public function testAQueryReadAgainWithOtherColumnsFillsThose(string $driver): void
    {
        $this->start($driver);
        $query = Book::query()->orderBy('id');
        self::assertSame(1, $query->first()?->votes);
        $query->select('title');
        self::assertSame('{"id":1,"title":"Alpha"}', json_encode($query->first(), JSON_THROW_ON_ERROR));
        $copy = clone $query;
        $query->select('votes');
        self::assertSame('{"id":1,"votes":1}', json_encode($query->first(), JSON_THROW_ON_ERROR));
        self::assertSame('{"id":1,"title":"Alpha"}', json_encode($copy->first(), JSON_THROW_ON_ERROR));
        $query->select('title')->with('author');
        self::assertSame(
            '{"id":1,"title":"Alpha","author_id":1,"author":{"id":1,"name":"Ada"}}',
            json_encode($query->first(), JSON_THROW_ON_ERROR),
            'The key a relation adds is filled as well.',
        );
    }
}
