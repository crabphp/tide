<?php

declare(strict_types=1);

namespace Crab\Tide;

/**
 * Which of the relation attributes a relation is declared with; see Description.
 */
enum RelationKind: string
{
    case BelongsTo = 'belongs_to';
    case HasOne = 'has_one';
    case HasMany = 'has_many';
    case BelongsToMany = 'belongs_to_many';
    case MorphTo = 'morph_to';
    case MorphOne = 'morph_one';
    case MorphMany = 'morph_many';
    case MorphToMany = 'morph_to_many';
    case MorphedByMany = 'morphed_by_many';

    /**
     * Whether the relation is a list of models, not one.
     */
    public function many(): bool
    {
        return match ($this) {
            self::BelongsTo, self::HasOne, self::MorphTo, self::MorphOne => false,
            default => true,
        };
    }
}
