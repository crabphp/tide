<?php

declare(strict_types=1);

namespace Crab\Tide;

/**
 * One column of a model; see Description.
 */
final readonly class DescribedColumn
{
    /**
     * @param string $name The property.
     * @param string $column The table's column, which #[ColumnName] may call otherwise.
     * @param string $type One of the constants of Crab\Contracts\Database\Field: Field::INT, Field::ENUM, Field::DATE.
     *     Field::CAST for a property an attribute of its own reads, #[Json] included.
     * @param class-string<\BackedEnum>|null $enum The enum, when the type is Field::ENUM.
     * @param bool $json Whether the property is an array, which a column only holds written as text: #[Json], or a cast
     *     of the application's that reads an array.
     * @param class-string<\Crab\Contracts\Database\Cast>|null $cast The attribute, when the type is Field::CAST.
     * @param bool $hidden Whether the property is #[Hidden], and so left out of JSON.
     */
    public function __construct(
        public string $name,
        public string $column,
        public string $type,
        public bool $nullable,
        public ?string $enum,
        public bool $json,
        public ?string $cast,
        public bool $hidden,
    ) {}
}
