<?php

declare(strict_types=1);

namespace Crab\Tide;

/**
 * One relation of a model; see Description.
 */
final readonly class DescribedRelation
{
    /**
     * @param string $name The property.
     * @param class-string<Model>|null $related The related model; null for a MorphTo, which has $targets instead.
     * @param list<class-string<Model>> $targets The models a MorphTo may belong to; empty for any other relation.
     * @param bool $hidden Whether the property is #[Hidden], and so left out of JSON.
     */
    public function __construct(
        public string $name,
        public RelationKind $kind,
        public ?string $related,
        public array $targets,
        public bool $hidden,
    ) {}
}
