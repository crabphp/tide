# Changelog

## 0.3.5 — 2026-12-25

- Reading models and writing them as JSON takes about 40% less time for a list of 100, and reading 10,000 models takes as long as reading them as records. What is the same for every row of a query is worked out once, and a value that already has its type is not converted. `benchmarks/json.php` measures it; see [BENCHMARKS.md](BENCHMARKS.md).

## 0.3.4 — 2026-12-23

- `save()` throws `RowGone` when the row of a stored model was deleted meanwhile. It used to do nothing and say that it had saved. `RowGone` is an `HttpError` of status 404, and has the `model` and the `id`.
- `Description::of(Book::class)` says what a model declares, for code that works with any model: its table and key, its columns with their type, enum, cast and whether they may be null, its relations with their kind and related model, and its counts, each with whether it is `#[Hidden]`. It is read from the class alone, without a database.
- `keys()` of a described relation says the columns its rows are matched by, the pivot's and the morph's type among them, and `Description::$query` the class of the model's queries.
- `ModelQuery::builder()` and `ModelQuery::models()` are public: the query builder under a model query, for what the model query has no method for, and its rows as models with the relations and counts asked for.

## 0.3.3 — 2026-12-22

- `#[Table(morph: 'App\Models\Post')]` is accepted: a morph name is a value the type column holds, so it may be the class name Laravel wrote there. It was held to the letters of a table name.

## 0.3.2 — 2026-11-17

- `wasChanged()` and `wasChanged('status')` say whether the last `save()` wrote any column, or those named. A rollback takes it back with the write. A model now keeps the names of the properties its last save wrote beside its snapshot.
- `Model::loadCount($posts, 'comments')` reads `#[Count]` properties into models already read, as `withCount()` does for a query, with conditions too.
- `Factory::has('books', BookFactory::new()->count(3))` creates related models for each model a factory creates, nested as deep as needed: a `HasMany`, `HasOne`, `MorphMany` or `MorphOne` gets the key, and a many-to-many relation links them.
- `composer analyze` runs Mago's static analysis, which now sees the framework and PHPUnit, against a baseline of its starting findings.

## 0.3.1 — 2026-11-17

- `withCount('comments')` reads how many related rows each model has into a `#[Count('comments')] public int $comments_count;` property, with a subquery in the same statement. A count is no column: `save()` never writes it, and it is uninitialised until a query asks for it. A count with a condition has a property of its own, named to `withCount()` with a closure after it. Counts work with `select()`, pages and relation constraints.
- `save(['title' => 'Beta', 'author_id' => 2])` assigns the values and saves, as one change. Each key must be one of the model's columns, and a value of the wrong type is a `TypeError` with nothing assigned.
- `isDirty()`, `isDirty('status')`, `dirty()` and `original('status')` say what `save()` would write and what a column held when read or last saved, by the same comparison `save()` makes.
- `firstOrNew()`, `firstOrCreate()` and `updateOrCreate()` on a model query: the first matching model, or the new one a closure makes with `new`, unsaved, saved, or changed by a second closure and saved.
- Scopes: a `ModelQuery` subclass named after the model, `PostQuery` beside `Post`, holds the model's own conditions as real methods; `#[Table(query: ...)]` names one called otherwise. A class of that name that does not extend `ModelQuery` is left alone. Every query of the model is one, `related()` and the queries `with()`, `whereHas()` and `withCount()` closures are given included, so `Post::query()->published()->by($author)` chains in any order. `ModelQuery` is no longer final; its constructor is.
- `latest()` and `oldest()` are back, ordering by the model's creation time, or the column given, and refusing a model that keeps none.
- `Factory` makes models for tests and seeders: `BookFactory::new()->count(3)->for('author', $ada)->state(['votes' => 10])->create()`, with a sequence number for unique values. A factory is never changed; each method returns a new one.

## 0.3.0 — 2026-11-16

- `findOrFail()` on a model and a model query, and `firstOrFail()` on a model query, return the model or throw `ModelNotFound`. It implements the framework's `HttpError`, so an action that lets it through answers 404 with "No such order.", naming the model in words and never its class or the key. The class and the key are on the exception. Write `find($id) ?? throw new HttpException(...)` where the status or message should differ.

## 0.2.0 — 2026-11-12

Requires `crabphp/framework` ^0.7.2, for its loan guard and typed queries.

- Many-to-many polymorphic relations: `#[MorphToMany(Tag::class, 'taggable')]` and `#[MorphedByMany(Post::class, 'taggable')]`, through one pivot whose type column keeps every read to its own model.
- `attach()`, `detach()` and `sync()` write a many-to-many relation's links, plain or polymorphic, by the related models' keys, each in one transaction.
- `sum()`, `avg()`, `min()`, `max()`, `pluck()` and `value()` read only the model's own columns and give them as its properties hold them: a date as a `DateTimeImmutable`, an enum as the enum, a `#[Json]` column decoded. They used to accept any column or expression and give raw database values. `sum()` and `avg()` take only number columns.
- `select()` and `except()` read some of a model's own columns. The others are left uninitialised, so reading one fails instead of giving a default or a null, JSON leaves them out and `save()` writes only what changed. The key, the keys relations are matched by and a cursor page's order columns are always read.
- **Tide does the ORM's job only (breaking).** It maps rows and relations and saves models, and does what the model's types can say; what they cannot is the query builder's. A model query returns models only, with no joins and no `into()` handoff: filter by related rows with `whereHas()`. Removed from model queries: `tap()`, `when()`, `whereRaw()` and `orWhereRaw()`, `orderByDesc()`, `latest()`, `oldest()`, `forPage()`, `count($column)`, and the writes `update()`, `increment()`, `decrement()` and `delete()`. Removed from models: `saveMany()` and `insertMany()`. Each is the query builder's, started on the database: `$db->current()->table('books')->where(...)->pluck('title')`. Use `orderBy($column, 'desc')`, a PHP `if` for an optional condition, and `save()` for each model inside a transaction.
- **Behaviour change:** an insert writes null as NULL. A property never given a value, declared without a default, is what is left to the database's default; a `= null` default or an assigned null used to be left out too, so the row held the default while the model said null. Declare a column whose database default you want without a PHP default.
- A save that would have Tide fill in a hooked property, a database-numbered key or a kept time in an empty property, is refused before it writes: PHP cannot make such a property uninitialised again when the transaction is rolled back, and a retry reused the old key.
- A JSON-path condition, `where('meta->colour', 'blue')`, is written with the model's table.
- A failed `associate()` leaves the model as it was. A refused `MorphTo` target used to have its type column set already, so the next `save()` stored the wrong owner.
- A model query cannot run after the loan it was made in, even when the same connection is lent again (with the framework's loan guard).
- A model query's pages are `Page<Book>` and `CursorPage<Book>`, and `chunkById()` passes `list<Book>`, for static analysis.
- Polymorphic relations: `#[MorphTo]` belongs to one of the models its union type lists, by a type column holding the model's morph name, its table's name or `#[Table(morph: ...)]`, and an id column. `#[MorphMany]` and `#[MorphOne]` are its other side and keep every read to their own type. `associate()` points a `BelongsTo` or `MorphTo` at a model, and `Model::morphName()` gives the name stored for it.

## 0.1.0 — 2026-11-12

The first release, for `crabphp/framework` ^0.7.

- `Model::saveMany()` saves several models of one class, new or stored, in one transaction, and returns them with their keys and times.
- `Model::insertMany()` inserts new models of one class together and returns how many rows it inserted; models whose key was given are stored afterwards.
- An empty alternative, `orWhere([])` or a group that adds nothing, after a real filter on a `related()` query is left out instead of reaching every child.
- A model says how its dates are written in JSON by overriding `serializeDate()`; ISO 8601 with the offset unless it does.
- `whereRaw()` and `orWhereRaw()` on a model query, with bindings, for a condition it has no method for; `tap()` inside a condition closure is refused and points to them.
- On a many-to-many relation, the columns given to `pluck()`, `count()`, `chunkById()` and a two-argument `whereColumn()` are the related model's.
- An empty filter (an empty array, an empty group, a `when()` that adds nothing) before the first `orWhere()` of a `related()` query no longer lets that `orWhere()` reach every child.
- A rollback puts back the times Tide wrote, so a retry stamps its own; kept times are in PHP's default zone, as they read back.
- A model that only extends `Model` works: its table is named after the class (`OrderItem` reads `order_items`), a property that is another model belongs to it, and relation keys and the pivot are named after the models. `#[Table]` and the relation attributes' names are now optional and say the exceptions.
- `created_at` and `updated_at` are kept when a model declares them as dates, in saves and in bulk changes, from the application's clock. `#[Timestamps]` names other columns or turns one off. `Tide::use()` takes the clock as a second argument.
- A null property is left out of an insert, so the database's default applies.
- A model saved or deleted in a transaction that is rolled back is again what the database holds, so the callback can be run again.
- Persistence and relation matching use raw mapped values; JSON reads only visible mapped properties through getters. Asymmetric column setters are supported; hooked or asymmetric relations are refused.
- Queries retain their database and refuse a captured loan that is no longer current. Related model predicates keep their parent constraint across OR conditions.
- Bulk writes validate model columns and convert increment/decrement extras; self-table relation predicates on bulk writes are refused with a keys-first alternative.
- Grouping closures now receive `ModelQuery`; default cursors use the declared key, and chunks inherit the framework's ordered-query refusal.
- Mutable dates keep immutable snapshots. Single relations hydrate only the winning row per parent key; default related-key ordering applies to eager loads only.

- Typed whole-row models with explicit table and column mapping, casts, hook-safe hydration and JSON hiding.
- Query-builder conditions, aggregates, pagination, chunks and bulk changes through contract types.
- Explicit belongs-to, has-one, has-many and many-to-many relations, batched loading, nested constraints and relation existence queries.
- Snapshot-based inserts and changed-column updates, stored-key deletion and refresh, with current-transaction connections.
- Lazy plugin registration, SQLite and both MySQL driver tests, executable README examples and reading measurements.
