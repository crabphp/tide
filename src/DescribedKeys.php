<?php

declare(strict_types=1);

namespace Crab\Tide;

/**
 * The columns a relation's rows are matched by; see DescribedRelation::keys().
 *
 * Rows go together where the model's $local equals the related model's
 * $foreign. With a pivot, $local equals the pivot's $pivotLocal and $foreign
 * its $pivotForeign. A morph also asks that its $type column holds $morph.
 */
final readonly class DescribedKeys
{
    /**
     * @param string $local A column of the model that declares the relation.
     * @param string|null $foreign A column of the related model; null for a MorphTo, which points at the key of each of its targets.
     * @param string|null $pivot The table between the two, of a relation that has one.
     * @param string|null $pivotLocal The pivot's column that holds $local.
     * @param string|null $pivotForeign The pivot's column that holds $foreign.
     * @param string|null $type The column that says which model a morph's row belongs to: the model's own for a
     *     MorphTo, the pivot's where there is one, and otherwise the related model's.
     * @param string|null $morph What $type holds for this relation; null for a MorphTo, whose row says it.
     */
    public function __construct(
        public string $local,
        public ?string $foreign,
        public ?string $pivot = null,
        public ?string $pivotLocal = null,
        public ?string $pivotForeign = null,
        public ?string $type = null,
        public ?string $morph = null,
    ) {}
}
