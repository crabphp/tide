<?php

declare(strict_types=1);

namespace Crab\Tide;

/**
 * A model's table, its key, its database, its morph name: what a
 * #[MorphTo] type column holds for it, the table's name unless said, and
 * the ModelQuery subclass its queries are made of, for scopes of its own:
 * the class named after the model and Query, beside it, unless said.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Table
{
    public function __construct(
        public ?string $name = null,
        public string $key = 'id',
        public ?string $database = null,
        public ?string $morph = null,
        /** @var class-string<ModelQuery>|null */
        public ?string $query = null,
    ) {
        if ($name !== null) {
            Table::identifier($name, self::class . '::$name');
        }
        if ($morph !== null) {
            // A value the type column holds, always bound, never SQL: a class name is one too.
            if (preg_match('/^[^\s\p{C}]+$/Du', $morph) !== 1) {
                throw new \LogicException(self::class
                . '::$morph must be what the type column holds: text with no spaces or control characters.');
            }
        }
        Table::identifier($key, self::class . '::$key');
    }

    /**
     * @internal Names are identifiers, never SQL fragments.
     */
    public static function identifier(string $name, string $where): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1) {
            throw new \LogicException(
                "{$where} must name a table or column; use letters, digits and underscores, starting with a letter or underscore.",
            );
        }
    }
}
