<?php

declare(strict_types=1);

namespace Crab\Tide;

/**
 * What a model declares, for code that works with any model: an admin
 * panel, an exporter, a generator. It is read from the class alone, opens
 * no connection and says nothing of a row:
 *
 *     $book = Description::of(Book::class);
 *     $book->columns['status']->enum;       // BookStatus::class
 *     $book->relations['author']->related;  // Author::class
 *
 * A model Tide would refuse is refused here with the same message.
 */
final readonly class Description
{
    /**
     * @param class-string<Model> $model
     * @param string|null $database The configured database the model names, or null for the default one.
     * @param DescribedColumn|null $key The key's column, which is among $columns too; null for a model without one.
     * @param array<string, DescribedColumn> $columns By property, in the order declared.
     * @param array<string, DescribedRelation> $relations By property, in the order declared.
     * @param array<string, DescribedCount> $counts By property, in the order declared.
     * @param class-string<ModelQuery> $query The class of the model's queries, which has its scopes.
     */
    private function __construct(
        public string $model,
        public string $table,
        public ?string $database,
        public ?DescribedColumn $key,
        public array $columns,
        public array $relations,
        public array $counts,
        public string $query,
    ) {}

    /**
     * @param class-string<Model> $model
     */
    public static function of(string $model): self
    {
        $map = ModelMap::of($model);
        $columns = $relations = $counts = [];
        foreach ($map->fields as $name => $field) {
            $type = new \ReflectionProperty($model, $name)->getType();
            /** @var class-string<\BackedEnum>|null $enum */
            $enum = $field->enum;
            $columns[$name] = new DescribedColumn(
                $name,
                $field->column,
                $field->type,
                $field->nullable,
                $enum,
                $field->cast !== null && $type instanceof \ReflectionNamedType && $type->getName() === 'array',
                $field->cast === null ? null : $field->cast::class,
                isset($map->hidden[$name]),
            );
        }
        foreach ($map->relations as $name => $relation) {
            /** @var class-string<Model>|null $related */
            $related = $relation->related === '' ? null : $relation->related;
            $relations[$name] = new DescribedRelation(
                $model,
                $name,
                self::kind($model, $relation),
                $related,
                $relation->targets,
                isset($map->hidden[$name]),
            );
        }
        foreach ($map->counts as $name => $relation) {
            $counts[$name] = new DescribedCount($name, $relation, isset($map->hidden[$name]));
        }
        return new self(
            $model,
            $map->table,
            $map->database,
            $map->key === null ? null : $columns[$map->key->property],
            $columns,
            $relations,
            $counts,
            $map->queryClass,
        );
    }

    /**
     * @param class-string<Model> $model
     */
    private static function kind(string $model, Relation $relation): RelationKind
    {
        if ($relation->pivotMorph !== null) {
            // Both sides of a morph pivot are kept as a BelongsToMany; only the declaration says which side this is.
            $morphed = new \ReflectionProperty($model, $relation->property)->getAttributes(MorphedByMany::class);
            return $morphed === [] ? RelationKind::MorphToMany : RelationKind::MorphedByMany;
        }
        return match (true) {
            $relation->attribute instanceof BelongsTo => RelationKind::BelongsTo,
            $relation->attribute instanceof HasOne => RelationKind::HasOne,
            $relation->attribute instanceof HasMany => RelationKind::HasMany,
            $relation->attribute instanceof MorphTo => RelationKind::MorphTo,
            $relation->attribute instanceof MorphOne => RelationKind::MorphOne,
            $relation->attribute instanceof MorphMany => RelationKind::MorphMany,
            default => RelationKind::BelongsToMany,
        };
    }
}
