<?php

declare(strict_types=1);

namespace Crab\Tide;

/**
 * One #[Count] of a model; see Description.
 */
final readonly class DescribedCount
{
    /**
     * @param string $name The property, which withCount() takes.
     * @param string $relation The relation it counts.
     * @param bool $hidden Whether the property is #[Hidden], and so left out of JSON.
     */
    public function __construct(
        public string $name,
        public string $relation,
        public bool $hidden,
    ) {}
}
