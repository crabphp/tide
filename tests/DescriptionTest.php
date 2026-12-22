<?php

declare(strict_types=1);

namespace Crab\Tide\Tests;

use Crab\Contracts\Database\Field;
use Crab\Database\Json;
use Crab\Tide\Count;
use Crab\Tide\DescribedKeys;
use Crab\Tide\Description;
use Crab\Tide\HasMany;
use Crab\Tide\Hidden;
use Crab\Tide\Model;
use Crab\Tide\ModelQuery;
use Crab\Tide\MorphedByMany;
use Crab\Tide\MorphMany;
use Crab\Tide\MorphOne;
use Crab\Tide\MorphTo;
use Crab\Tide\MorphToMany;
use Crab\Tide\RelationKind;
use Crab\Tide\Table;
use Crab\Tide\Tests\Support\AsMoney;
use Crab\Tide\Tests\Support\Author;
use Crab\Tide\Tests\Support\Book;
use Crab\Tide\Tests\Support\BookQuery;
use Crab\Tide\Tests\Support\Chapter;
use Crab\Tide\Tests\Support\Isbn;
use Crab\Tide\Tests\Support\Price;
use Crab\Tide\Tests\Support\Status;
use Crab\Tide\Tests\Support\Tag;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/Models.php';

final class DescriptionTest extends TestCase
{
    public function testColumnsSayTheirTypeWithoutADatabase(): void
    {
        $book = Description::of(Book::class);
        self::assertSame(Book::class, $book->model);
        self::assertSame('tide_books', $book->table);
        self::assertNull($book->database);
        self::assertSame($book->columns['id'], $book->key);
        self::assertSame(
            ['id', 'title', 'author_id', 'status', 'votes', 'meta', 'publishedAt', 'secret'],
            array_keys($book->columns),
        );
        self::assertSame(Field::INT, $book->columns['votes']->type);
        self::assertFalse($book->columns['votes']->nullable);
        self::assertTrue($book->columns['author_id']->nullable);
        self::assertSame(Field::ENUM, $book->columns['status']->type);
        self::assertSame(Status::class, $book->columns['status']->enum);
        self::assertNull($book->columns['title']->enum);
        self::assertSame(['publishedAt', 'published_at', Field::DATE], [
            $book->columns['publishedAt']->name,
            $book->columns['publishedAt']->column,
            $book->columns['publishedAt']->type,
        ]);
        self::assertTrue($book->columns['secret']->hidden);
        self::assertFalse($book->columns['title']->hidden);
    }

    public function testAnArrayIsJsonAndAnotherCastIsNot(): void
    {
        $meta = Description::of(Book::class)->columns['meta'];
        self::assertSame([Field::CAST, true, Json::class], [$meta->type, $meta->json, $meta->cast]);
        $amount = Description::of(Price::class)->columns['amount'];
        self::assertSame([Field::CAST, false, AsMoney::class], [$amount->type, $amount->json, $amount->cast]);
        self::assertNull(Description::of(Book::class)->columns['title']->cast);
    }

    public function testRelationsSayTheirKindAndTheRelatedModel(): void
    {
        $relations = Description::of(Book::class)->relations;
        $said = [];
        foreach ($relations as $name => $relation) {
            self::assertSame($name, $relation->name);
            self::assertSame([], $relation->targets);
            $said[$name] = [$relation->kind, $relation->related, $relation->kind->many()];
        }
        self::assertSame(
            [
                'author' => [RelationKind::BelongsTo, Author::class, false],
                'chapters' => [RelationKind::HasMany, Chapter::class, true],
                'isbn' => [RelationKind::HasOne, Isbn::class, false],
                'tags' => [RelationKind::BelongsToMany, Tag::class, true],
            ],
            $said,
        );
    }

    public function testPolymorphicRelationsKeepTheirKind(): void
    {
        $post = Description::of(DescribedPost::class)->relations;
        self::assertSame(RelationKind::MorphMany, $post['remarks']->kind);
        self::assertSame(RelationKind::MorphOne, $post['remark']->kind);
        self::assertSame(RelationKind::MorphToMany, $post['labels']->kind);
        self::assertSame(DescribedLabel::class, $post['labels']->related);
        self::assertSame(RelationKind::MorphedByMany, Description::of(DescribedLabel::class)->relations['posts']->kind);
        $owner = Description::of(DescribedRemark::class)->relations['remarkable'];
        self::assertSame(RelationKind::MorphTo, $owner->kind);
        self::assertNull($owner->related);
        self::assertSame([DescribedPost::class, DescribedLabel::class], $owner->targets);
    }

    public function testARelationSaysTheColumnsItsRowsAreMatchedBy(): void
    {
        $book = Description::of(Book::class)->relations;
        self::assertEquals(new DescribedKeys('author_id', 'id'), $book['author']->keys());
        self::assertEquals(new DescribedKeys('id', 'book_id'), $book['chapters']->keys());
        self::assertEquals(new DescribedKeys('id', 'book_id'), $book['isbn']->keys());
        self::assertEquals(new DescribedKeys('id', 'id', 'tide_book_tag', 'book_id', 'tag_id'), $book['tags']->keys());
    }

    public function testAMorphSaysItsTypeColumnAndWhatItHolds(): void
    {
        $post = Description::of(DescribedPost::class)->relations;
        $remarks = new DescribedKeys('id', 'remarkable_id', type: 'remarkable_type', morph: 'described_posts');
        self::assertEquals($remarks, $post['remarks']->keys());
        self::assertEquals($remarks, $post['remark']->keys());
        self::assertEquals(
            new DescribedKeys(
                'id',
                'id',
                'labelables',
                'labelable_id',
                'described_label_id',
                'labelable_type',
                'described_posts',
            ),
            $post['labels']->keys(),
        );
        self::assertEquals(
            new DescribedKeys(
                'id',
                'id',
                'labelables',
                'described_label_id',
                'labelable_id',
                'labelable_type',
                'described_posts',
            ),
            Description::of(DescribedLabel::class)->relations['posts']->keys(),
        );
        self::assertEquals(
            new DescribedKeys('remarkable_id', null, type: 'remarkable_type'),
            Description::of(DescribedRemark::class)->relations['remarkable']->keys(),
        );
    }

    public function testTheClassOfItsQueriesIsNamed(): void
    {
        self::assertSame(BookQuery::class, Description::of(Book::class)->query);
        self::assertSame(ModelQuery::class, Description::of(Author::class)->query);
    }

    public function testCountsNameTheirRelationAndWhatIsHiddenSaysSo(): void
    {
        $author = Description::of(Author::class)->counts;
        self::assertSame(['books_count', 'popular_books_count'], array_keys($author));
        self::assertSame(['popular_books_count', 'books', false], [
            $author['popular_books_count']->name,
            $author['popular_books_count']->relation,
            $author['popular_books_count']->hidden,
        ]);
        $keyless = Description::of(DescribedKeyless::class);
        self::assertNull($keyless->key);
        self::assertSame('reports', $keyless->database);
        self::assertTrue($keyless->relations['books']->hidden);
        self::assertTrue($keyless->counts['books_count']->hidden);
    }

    public function testAModelTideRefusesIsRefusedWithItsMessage(): void
    {
        $message = '';
        try {
            Description::of(DescribedUntyped::class);
        } catch (\LogicException $error) {
            $message = $error->getMessage();
        }
        self::assertStringContainsString('has no type; declare one', $message);
    }
}

final class DescribedUntyped extends Model
{
    public int $id;
    public $name;
}

final class DescribedPost extends Model
{
    public int $id;
    #[MorphMany(DescribedRemark::class)]
    public array $remarks;
    #[MorphOne]
    public ?DescribedRemark $remark;
    #[MorphToMany(DescribedLabel::class, 'labelable')]
    public array $labels;
}

final class DescribedLabel extends Model
{
    public int $id;
    #[MorphedByMany(DescribedPost::class, 'labelable')]
    public array $posts;
}

final class DescribedRemark extends Model
{
    public int $id;
    public string $remarkable_type;
    public int $remarkable_id;
    #[MorphTo]
    public DescribedPost|DescribedLabel $remarkable;
}

#[Table('keyless', database: 'reports')]
final class DescribedKeyless extends Model
{
    public string $name;
    #[Hidden, HasMany(Book::class, 'author_id', 'name')]
    public array $books;
    #[Hidden, Count('books')]
    public int $books_count;
}
