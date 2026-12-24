<?php

declare(strict_types=1);

namespace Crab\Tide;

use Crab\Contracts\Database\Cast;
use Crab\Contracts\Database\Connection;
use Crab\Contracts\Database\Database;
use Crab\Contracts\Database\Field;
use Crab\Database\ColumnName;

/**
 * A model's declaration, read once. Only code metadata is cached.
 *
 * @internal
 */
final class ModelMap
{
    /**
     * @var array<class-string<Model>, self>
     */
    private static array $maps = [];
    private readonly \ReflectionClass $reflection;
    private readonly \Closure $remember;
    /**
     * Whether no property of the class has a hook, so that its values can be read at once.
     */
    private readonly bool $plain;
    /**
     * @var array<string, \ReflectionProperty>
     */
    private readonly array $setters;
    /**
     * @var array<string, \ReflectionProperty> Mapped public properties only.
     */
    private readonly array $readers;
    /**
     * @var array<string, string>
     */
    private readonly array $missing;
    /**
     * @var list<string> The properties that are not #[Hidden], in declaration order.
     */
    private readonly array $visible;
    /**
     * @var array<string, \Closure> Each makes one property of a model uninitialised.
     */
    private array $forgetters = [];

    /**
     * @param class-string<Model> $class
     * @param array<string, Field> $fields By property, in declaration order.
     * @param array<string, Field> $columns By column.
     * @param array<string, Relation> $relations
     * @param list<string> $properties
     * @param array<string, true> $hidden
     * @param array<string, \ReflectionProperty> $setters
     * @param array<string, \ReflectionProperty> $readers
     * @param array<string, string> $counts The #[Count] properties, with the relation each counts.
     * @param class-string<ModelQuery> $queryClass
     */
    private function __construct(
        public readonly string $class,
        public readonly string $table,
        public readonly ?string $database,
        public readonly ?Field $key,
        public readonly array $fields,
        public readonly array $columns,
        public readonly array $relations,
        public readonly array $properties,
        public readonly array $hidden,
        array $setters,
        array $readers,
        public readonly ?Field $createdAt = null,
        public readonly ?Field $updatedAt = null,
        public readonly string $morph = '',
        public readonly array $counts = [],
        public readonly string $queryClass = ModelQuery::class,
    ) {
        $this->reflection = new \ReflectionClass($class);
        $plain = true;
        for ($declared = $this->reflection; $declared !== false && $plain; $declared = $declared->getParentClass()) {
            $hooked = array_filter($declared->getProperties(), static fn(\ReflectionProperty $property): bool => $property->hasHooks());
            $plain = $hooked === [];
        }
        $this->plain = $plain;
        $this->setters = $setters;
        $this->readers = $readers;
        $this->remember = \Closure::bind(
            static function (Model $model, array $values): void {
                $model->storedValues = $values;
            },
            null,
            Model::class,
        );
        $missing = [];
        foreach ($fields as $name => $field) {
            $missing[$name] = "{$class}::\${$name} reads the column \"{$field->column}\", which the query did not read; name it in select(), leave select() out to read every column, or use a record for a projection.";
        }
        $this->missing = $missing;
        $this->visible = array_values(array_filter(
            $properties,
            static fn(string $name): bool => !isset($hidden[$name]),
        ));
    }

    public static function of(string $class): self
    {
        return self::$maps[$class] ??= self::inspect($class);
    }

    /**
     * A query of this model, of the class #[Table(query: ...)] names.
     *
     * @return ModelQuery<Model>
     */
    public function query(Database $database, ?Connection $connection = null, ?string $alias = null): ModelQuery
    {
        return new $this->queryClass($this, $database, $connection, $alias);
    }

    public function requireKey(): Field
    {
        return (
            $this->key ?? throw new \LogicException(
                "{$this->class} has no key property; declare public int \$id; and map it to the table's key column with #[ColumnName] when its name differs.",
            )
        );
    }

    public function relation(string $name): Relation
    {
        return (
            $this->relations[$name] ?? throw new \LogicException(
                "{$this->class} has no relation \"{$name}\"; use one of its declared relations: "
                . (implode(', ', array_keys($this->relations)) ?: '(none; declare a relation property)')
                . '.',
            )
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, true>|null $only The properties the query selected, or null for every one. The others
     *     are left uninitialised, a default included, so that reading one fails and saving never writes it.
     */
    public function hydrate(array $row, ?array $only = null): Model
    {
        $model = $this->reflection->newInstanceWithoutConstructor();
        $stored = [];
        foreach ($this->fields as $name => $field) {
            if ($only !== null && !isset($only[$name])) {
                if ($field->hasDefault) {
                    // A default the class gives, not a value the row has.
                    $this->forget($model, $name);
                }
                continue;
            }
            // @mago-expect analysis:mixed-assignment
            $value = $row[$field->column] ?? null;
            if ($value === null && !array_key_exists($field->column, $row)) {
                throw new \LogicException($this->missing[$name]);
            }
            // This runs for every column of every row, so what needs no work costs no call: a value that
            // already has its type is read as it is, and only an object needs a snapshot of its own.
            if (
                !(is_string($value) && $field->type === Field::STRING || is_int($value) && $field->type === Field::INT)
            ) {
                $value = $field->fromColumn($value);
            }
            if (isset($this->setters[$name])) {
                $this->setters[$name]->setRawValue($model, $value);
            } else {
                // As assign() does.
                // @mago-expect analysis:ambiguous-object-property-access,string-member-selector
                $model->{$name} = $value;
            }
            $stored[$name] = is_object($value) ? $this->snapshot($field, $value) : $value;
        }
        ($this->remember)($model, $stored);
        return $model;
    }

    public function assign(Model $model, string $name, mixed $value): void
    {
        if (isset($this->setters[$name])) {
            $this->setters[$name]->setRawValue($model, $value);
        } else {
            $model->{$name} = $value;
        }
    }

    /**
     * Makes a property uninitialised again, as it was before the database gave it a value.
     */
    public function forget(Model $model, string $name): void
    {
        // Bound to the class that declares it, which alone may unset a private(set) property.
        $forget =
            $this->forgetters[$name] ??= \Closure::bind(
                static function (Model $model) use ($name): void {
                    // @mago-expect analysis:string-member-selector
                    unset($model->{$name});
                },
                null,
                $this->readers[$name]->getDeclaringClass()->getName(),
            ) ?? throw new \LogicException("{$this->class}::\${$name} cannot be reached in its class.");
        try {
            $forget($model);
        } catch (\Error) {
            // A hooked property cannot be unset; it keeps the value the rollback undid.
        }
    }

    public function snapshot(Field $field, mixed $value): mixed
    {
        if ($field->cast !== null && is_object($value)) {
            return $field->toColumn($value);
        }
        return $value instanceof \DateTime ? \DateTimeImmutable::createFromMutable($value) : $value;
    }

    /**
     * Persistence reads only mapped, initialized columns, without evaluating hooks.
     *
     * @return array<string, mixed>
     */
    public function values(Model $model): array
    {
        if ($this->plain) {
            // No hook anywhere on the class, so reading it whole runs none; this scope sees only public properties.
            return array_intersect_key(get_object_vars($model), $this->fields);
        }
        $values = [];
        foreach ($this->fields as $name => $_) {
            if (!$this->initialized($model, $name)) {
                continue;
            }
            $values[$name] = $this->value($model, $name);
        }
        return $values;
    }

    /**
     * Whether a property must be read by every query: one with a hook and a default cannot be left
     * uninitialised, so leaving its column out would leave the default looking like the row's value.
     */
    public function mustRead(string $name): bool
    {
        return $this->readers[$name]->hasHooks() && $this->readers[$name]->hasDefaultValue();
    }

    /**
     * Whether a property has a hook, which PHP cannot make uninitialised again.
     */
    public function hooked(string $name): bool
    {
        return $this->readers[$name]->hasHooks();
    }

    /**
     * Whether a property may be assigned only inside its class, by private(set) or protected(set).
     */
    public function restricted(string $name): bool
    {
        return $this->readers[$name]->isPrivateSet() || $this->readers[$name]->isProtectedSet();
    }

    public function initialized(Model $model, string $name): bool
    {
        return $this->readers[$name]->isInitialized($model);
    }

    public function value(Model $model, string $name): mixed
    {
        return $this->readers[$name]->getRawValue($model);
    }

    /**
     * The application's view, read outside Model's private scope and only after the hidden filter.
     *
     * @return array<string, mixed>
     */
    public function visibleValues(Model $model): array
    {
        $values = [];
        if ($this->plain) {
            // As in values(): without hooks the class is read whole, and what is uninitialised is not there.
            $all = get_object_vars($model);
            foreach ($this->visible as $name) {
                if (!array_key_exists($name, $all)) {
                    continue;
                }
                $values[$name] = $all[$name];
            }
            return $values;
        }
        foreach ($this->visible as $name) {
            if (!$this->initialized($model, $name)) {
                continue;
            }
            $values[$name] = $model->{$name};
        }
        return $values;
    }

    private static function inspect(string $class): self
    {
        if (!is_subclass_of($class, Model::class)) {
            throw new \LogicException("{$class} cannot be a model; declare a class extending " . Model::class . '.');
        }
        $reflection = new \ReflectionClass($class);
        if ($reflection->isAbstract()) {
            throw new \LogicException("{$class} is abstract; query a concrete model that extends it.");
        }
        // Without #[Table] the table is named after the class: OrderItem reads order_items.
        $attributes = $reflection->getAttributes(Table::class);
        $table = $attributes === [] ? new Table() : $attributes[0]->newInstance();
        $tableName = $table->name ?? Names::table($class);
        $fields = $columns = $relations = $hidden = $setters = $readers = $counts = [];
        $properties = [];
        foreach (self::properties($reflection) as $name => $property) {
            if ($property->isStatic()) {
                continue;
            }
            $relationAttributes = array_filter($property->getAttributes(), static fn(\ReflectionAttribute $attribute): bool => in_array(
                $attribute->getName(),
                [
                    BelongsTo::class,
                    HasOne::class,
                    HasMany::class,
                    BelongsToMany::class,
                    MorphTo::class,
                    MorphOne::class,
                    MorphMany::class,
                    MorphToMany::class,
                    MorphedByMany::class,
                ],
                true,
            ));
            if ($property->isVirtual() && $relationAttributes === []) {
                continue;
            }
            $properties[] = $name;
            $readers[$name] = $property;
            if ($property->getAttributes(Hidden::class) !== []) {
                $hidden[$name] = true;
            }
            $where = "{$class}::\${$name}";
            $countAttributes = $property->getAttributes(Count::class);
            if ($countAttributes !== []) {
                if (
                    $relationAttributes !== []
                    || $property->getAttributes(ColumnName::class) !== []
                    || $property->getAttributes(Cast::class, \ReflectionAttribute::IS_INSTANCEOF) !== []
                ) {
                    throw new \LogicException(
                        "{$where} is a #[Count], which is no column and no relation; remove its other attributes.",
                    );
                }
                $type = $property->getType();
                if (
                    !$type instanceof \ReflectionNamedType
                    || $type->getName() !== 'int'
                    || $type->allowsNull()
                    || $property->hasDefaultValue()
                    || $property->isPromoted()
                    || $property->isReadOnly()
                    || $property->hasHooks()
                    || $property->isPrivateSet()
                    || $property->isProtectedSet()
                ) {
                    throw new \LogicException(
                        "{$where} is a #[Count]; declare it public int \${$name}; outside the constructor, without a default, hooks or readonly, so that reading it before withCount() fails.",
                    );
                }
                $counts[$name] = $countAttributes[0]->newInstance()->relation;
                continue;
            }
            if (count($relationAttributes) > 1) {
                throw new \LogicException(
                    "{$where} has two relation attributes; declare one relation on the property.",
                );
            }
            if ($relationAttributes !== []) {
                if (
                    $property->getAttributes(ColumnName::class) !== []
                    || $property->getAttributes(Cast::class, \ReflectionAttribute::IS_INSTANCEOF) !== []
                ) {
                    throw new \LogicException(
                        "{$where} is both a relation and a column mapping; remove its cast and #[ColumnName].",
                    );
                }
                $attribute = array_values($relationAttributes)[0]->newInstance();
                $relations[$name] = Relation::of($property, $attribute, $class);
                continue;
            }
            if (
                self::isModel($property)
                && $property->getAttributes(Cast::class, \ReflectionAttribute::IS_INSTANCEOF) === []
            ) {
                // A property that is another model belongs to it, by the column named after the property.
                $relations[$name] = Relation::of($property, new BelongsTo(), $class);
                continue;
            }
            if (self::isModels($property)) {
                throw new \LogicException(
                    "{$where} is a union of models; mark it #[MorphTo] to belong to one of them, with a type column and an id column.",
                );
            }
            if ($property->isReadOnly() || $reflection->isReadOnly()) {
                throw new \LogicException(
                    "{$where} is readonly; declare a writable public property, because a model changes.",
                );
            }
            $named = $property->getAttributes(ColumnName::class);
            try {
                $column = $named === [] ? $name : $named[0]->newInstance()->name;
            } catch (\InvalidArgumentException $error) {
                throw new \LogicException(
                    "{$where} has an invalid column name; write #[ColumnName('column_name')] with a valid identifier.",
                    previous: $error,
                );
            }
            Table::identifier($column, $where);
            $hasDefault = $property->hasDefaultValue();
            $field = Field::of(
                $property,
                $column,
                $hasDefault,
                $hasDefault ? $property->getDefaultValue() : null,
                'model',
            );
            if (isset($columns[$column])) {
                throw new \LogicException(
                    "{$class} cannot be a model: \${$columns[$column]->property} and \${$name} both map to the column \"{$column}\"; give each property its own column.",
                );
            }
            $fields[$name] = $columns[$column] = $field;
            if ($property->hasHooks() || $property->isPrivateSet() || $property->isProtectedSet()) {
                $setters[$name] = $property;
            }
        }
        foreach ($counts as $name => $relation) {
            $counted = $relations[$relation] ?? null;
            if ($counted === null || $counted->attribute instanceof MorphTo) {
                throw new \LogicException(
                    "{$class}::\${$name} counts \"{$relation}\", which is not "
                    . (
                        $counted === null
                            ? 'one of its relations'
                            : 'a relation that can be counted, as it belongs to one of several models'
                    )
                    . '; name one of: '
                    . (
                        implode(
                            ', ',
                            array_keys(array_filter(
                                $relations,
                                static fn(Relation $r): bool => !$r->attribute instanceof MorphTo,
                            )),
                        ) ?: '(none; declare a relation property)'
                    )
                    . '.',
                );
            }
        }
        // Unsaid, a model's queries are of the class named after it beside it, BookQuery for Book, when that
        // extends ModelQuery; a class of that name that does not, a search form's, is none of Tide's.
        $named = $class . 'Query';
        $queryClass = $table->query ?? (is_subclass_of($named, ModelQuery::class) ? $named : ModelQuery::class);
        if ($queryClass !== ModelQuery::class && !is_subclass_of($queryClass, ModelQuery::class)) {
            throw new \LogicException(
                "{$class} names {$queryClass} as its query; name a class extending " . ModelQuery::class . '.',
            );
        }
        $key = $columns[$table->key] ?? null;
        if ($key !== null && (!in_array($key->type, [Field::INT, Field::STRING], true) || $key->nullable)) {
            throw new \LogicException(
                "{$class}::\${$key->property} is the key; declare it as a non-nullable int or string.",
            );
        }
        $map = new self(
            $class,
            $tableName,
            $table->database,
            $key,
            $fields,
            $columns,
            $relations,
            $properties,
            $hidden,
            $setters,
            $readers,
            self::stamp($reflection, $columns, 'created'),
            self::stamp($reflection, $columns, 'updated'),
            $table->morph ?? $tableName,
            $counts,
            $queryClass,
        );
        foreach ($relations as $relation) {
            $relation->checkLocal($map);
        }
        return $map;
    }

    /**
     * The column #[Timestamps] names for one of its times, on the model or a parent of it.
     *
     * @param array<string, Field> $columns
     */
    private static function stamp(\ReflectionClass $class, array $columns, string $which): ?Field
    {
        $attributes = [];
        for ($declared = $class; $declared !== false && $attributes === []; $declared = $declared->getParentClass()) {
            $attributes = $declared->getAttributes(Timestamps::class);
        }
        if ($attributes === []) {
            // Unsaid, a model keeps the times it declares: created_at and updated_at, as dates.
            $field = $columns[$which . '_at'] ?? null;
            return $field !== null && $field->type === Field::DATE ? $field : null;
        }
        $column = $attributes[0]->newInstance()->{$which};
        if ($column === null) {
            return null;
        }
        $field = $columns[$column] ?? null;
        if ($field === null || $field->type !== Field::DATE) {
            throw new \LogicException(
                "{$class->getName()} has #[Timestamps] for the column \"{$column}\"; declare it as a date property, public ?\\DateTimeImmutable \${$column} = null;, or write #[Timestamps({$which}: null)] when the table has no such column.",
            );
        }
        return $field;
    }

    /**
     * Whether a property's type is another model, which makes it a relation.
     */
    private static function isModel(\ReflectionProperty $property): bool
    {
        $type = $property->getType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() && $type->getName() !== 'self') {
            return false;
        }
        $name = match ($type->getName()) {
            'self', 'static' => $property->getDeclaringClass()->getName(),
            'parent' => (string) $property->getDeclaringClass()->getParentClass()?->getName(),
            default => $type->getName(),
        };
        return is_subclass_of($name, Model::class);
    }

    /**
     * Whether a property's type is a union of models, which only a MorphTo can be.
     */
    private static function isModels(\ReflectionProperty $property): bool
    {
        $type = $property->getType();
        if (!$type instanceof \ReflectionUnionType) {
            return false;
        }
        foreach ($type->getTypes() as $member) {
            if (
                !$member instanceof \ReflectionNamedType
                || $member->getName() !== 'null' && !is_subclass_of($member->getName(), Model::class)
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Parents' declarations precede the child's, with overrides in place.
     *
     * @return array<string, \ReflectionProperty>
     */
    private static function properties(\ReflectionClass $class): array
    {
        $parent = $class->getParentClass();
        $properties = $parent === false ? [] : self::properties($parent);
        foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            // Read through the class that declares it: a parent's private(set) property is the parent's to assign.
            $declared = $property->getDeclaringClass()->getName();
            $properties[$property->getName()] = $declared === $class->getName()
                ? $property
                : new \ReflectionProperty($declared, $property->getName());
        }
        return $properties;
    }
}
