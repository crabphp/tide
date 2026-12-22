<?php

declare(strict_types=1);

namespace Crab\Tide;

/**
 * One relation of a model; see Description.
 */
final readonly class DescribedRelation
{
    /**
     * @param class-string<Model> $model The model that declares it.
     * @param string $name The property.
     * @param class-string<Model>|null $related The related model; null for a MorphTo, which has $targets instead.
     * @param list<class-string<Model>> $targets The models a MorphTo may belong to; empty for any other relation.
     * @param bool $hidden Whether the property is #[Hidden], and so left out of JSON.
     */
    public function __construct(
        public string $model,
        public string $name,
        public RelationKind $kind,
        public ?string $related,
        public array $targets,
        public bool $hidden,
    ) {}

    /**
     * The columns its rows are matched by. The related model is read for
     * them, so a relation Tide would refuse when it is used is refused here.
     */
    public function keys(): DescribedKeys
    {
        $map = ModelMap::of($this->model);
        $relation = $map->relation($this->name);
        $attribute = $relation->attribute;
        if ($attribute instanceof MorphTo) {
            return new DescribedKeys((string) $attribute->id, null, type: $attribute->type);
        }
        [, $local, $foreign] = $relation->keys($map);
        if (!$attribute instanceof BelongsToMany) {
            [$type, $morph] = $relation->morphType($map) ?? [null, null];
            return new DescribedKeys($local->column, $foreign->column, type: $type, morph: $morph);
        }
        [$type, $morph] = $relation->pivotType() ?? [null, null];
        return new DescribedKeys(
            $local->column,
            $foreign->column,
            $attribute->pivot,
            $attribute->key,
            $attribute->relatedKey,
            // Kept with its table, for a query that joins it.
            $type === null ? null : substr($type, strlen("{$attribute->pivot}.")),
            $morph,
        );
    }
}
