<?php

declare(strict_types=1);

namespace Crab\Tide;

use Crab\Contracts\Database\Connection;
use Crab\Contracts\Database\Field;

abstract class Model implements \JsonSerializable
{
    /**
     * @var array<string, mixed>|null Null until read or saved; cast objects use their written value.
     */
    private ?array $storedValues = null;
    /**
     * @var list<string> The properties the last save() wrote, for wasChanged().
     */
    private array $savedChanges = [];

    /**
     * @return ModelQuery<static>
     */
    public static function query(): ModelQuery
    {
        $map = ModelMap::of(static::class);
        return $map->query(Tide::database($map->database));
    }

    public static function find(int|string $id): ?static
    {
        return static::query()->find($id);
    }

    /**
     * @throws ModelNotFound answered with a 404 when no row has this key
     */
    public static function findOrFail(int|string $id): static
    {
        return static::query()->findOrFail($id);
    }

    /**
     * @param list<static> $models
     */
    public static function load(array $models, string|\Closure ...$relations): void
    {
        if ($models === []) {
            return;
        }
        $map = ModelMap::of(static::class);
        foreach ($models as $model) {
            if (!$model instanceof static || $model::class !== static::class) {
                throw new \LogicException(static::class
                . '::load() needs models of that class; pass one class at a time.');
            }
            if (!$model->stored()) {
                throw new \LogicException(static::class
                . '::load() received a new model; save it before loading relations.');
            }
        }
        $query = $map->query(Tide::database($map->database));
        Relations::load($query, $models, Relations::tree($map, $relations));
    }

    /**
     * Reads counts into models already read, as withCount() does for a query:
     * one statement for every thousand models, of their keys and the counts.
     *
     *     Post::loadCount($posts, 'comments');
     *
     * @param list<static> $models
     */
    public static function loadCount(array $models, string|\Closure ...$counts): void
    {
        if ($models === [] || $counts === []) {
            return;
        }
        $map = ModelMap::of(static::class);
        $key = $map->requireKey();
        $byKey = [];
        foreach ($models as $model) {
            if ($model::class !== static::class || !$model->stored()) {
                throw new \LogicException(static::class
                . '::loadCount() needs stored models of that class; save them first, and pass one class at a time.');
            }
            $byKey[$model->storedValues[$key->property]][] = $model;
        }
        foreach (array_chunk(array_keys($byKey), 1_000) as $keys) {
            $counted = static::query()
                ->select($key->column)
                ->withCount(...$counts)
                ->whereIn($key->column, $keys)
                ->get();
            foreach ($counted as $read) {
                foreach ($map->counts as $property => $_) {
                    if (!$map->initialized($read, $property)) {
                        continue;
                    }
                    foreach ($byKey[$read->storedValues[$key->property] ?? ''] ?? [] as $model) {
                        $map->assign($model, $property, $map->value($read, $property));
                    }
                }
            }
        }
    }

    /**
     * Inserts a new model, or writes what changed on a stored one. Values given
     * are assigned first, by property, as one change: ['title' => 'Beta'].
     * Each must be one of the model's columns, and a value of the wrong type
     * leaves the model as it was. Name the keys yourself: input passed whole,
     * $request->all(), would let a client write any column. When the row of a
     * stored model was deleted meanwhile, nothing is written and RowGone is thrown.
     *
     * @param array<string, mixed> $values
     */
    public function save(array $values = []): static
    {
        $map = ModelMap::of(static::class);
        $key = $map->requireKey();
        if ($values !== []) {
            $this->fill($map, $values);
        }
        $values = $map->values($this);
        if ($this->storedValues === null) {
            [$written, $givenKey, $stamps, $before] = $this->insertion($map, $key, $values);
            $connection = Tide::database($map->database)->current();
            $id = $connection->table($map->table)->insert($written);
            $this->inserted($map, $key, $connection, $givenKey, $stamps, $before, $id);
            return $this;
        }
        $written = [];
        $changed = $this->changes($map, $values);
        foreach ($changed as $name => $_) {
            $field = $map->fields[$name];
            $written[$field->column] = $field->toColumn($values[$name]);
        }
        if ($changed === []) {
            $this->savedChanges = [];
            return $this;
        }
        $stamp = $map->updatedAt;
        if ($stamp !== null && !array_key_exists($stamp->property, $changed)) {
            // A change is stamped, unless the application set the time itself.
            $now = Tide::now();
            $written[$stamp->column] = $stamp->toColumn($now);
            $changed[$stamp->property] = $now;
        } else {
            $stamp = null;
        }
        $restore = [];
        if ($stamp !== null) {
            $restore[$stamp->property] = $map->initialized($this, $stamp->property)
                ? [$map->value($this, $stamp->property)]
                : false;
            if ($restore[$stamp->property] === false && $map->hooked($stamp->property)) {
                // Checked before the statement, so that nothing is written that could not be taken back.
                throw new \LogicException(
                    static::class
                    . "::\${$stamp->property} has a hook and no value, and Tide would stamp it and have to take it back if the transaction is rolled back, which PHP cannot do for a hooked property; give it a value or declare it without hooks.",
                );
            }
        }
        $connection = Tide::database($map->database)->current();
        /** @var int|string $id */
        $id = $this->storedValues[$key->property];
        $row = $connection->table($map->table)->where($key->column, $id);
        // MySQL counts the rows it changed and not those it found, so of none it is asked whether the row is there: as
        // it is now, and not as this transaction first saw it. SQLite counts those it found.
        if (
            $row->update($written) === 0
            && (
                $connection->driver() === 'sqlite'
                || (clone $row)->select($key->column)->lockForUpdate()->first() === null
            )
        ) {
            throw new RowGone(static::class, $id);
        }
        $this->undoneBy($map, $connection, $this->storedValues, $restore);
        if ($stamp !== null) {
            $map->assign($this, $stamp->property, $changed[$stamp->property]);
        }
        $this->storedValues = array_replace($this->storedValues, $changed);
        $this->savedChanges = array_keys($changed);
        foreach ($map->relations as $name => $relation) {
            $columns = match (true) {
                $relation->attribute instanceof BelongsTo => [$relation->attribute->foreignKey],
                $relation->attribute instanceof MorphTo => [$relation->attribute->type, $relation->attribute->id],
                default => [],
            };
            if (array_intersect_key($written, array_flip($columns)) === []) {
                continue;
            }
            // Loaded for what the row pointed to before, it would answer with the old row.
            unset($this->{$name});
        }
        return $this;
    }

    /**
     * Whether the model has changes save() would write: of any column, or of
     * those named. A new model's every column with a value is a change.
     */
    public function isDirty(string ...$properties): bool
    {
        $dirty = $this->dirty();
        if ($properties === []) {
            return $dirty !== [];
        }
        $map = ModelMap::of(static::class);
        foreach ($properties as $name) {
            self::column($map, $name, 'isDirty');
            if (array_key_exists($name, $dirty)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the last save() wrote any column, or one of those named: an
     * insert writes every column it has, an update what changed and its
     * updated_at. A save that changed nothing, refresh() and delete() leave none.
     *
     *     $order->save();
     *     if ($order->wasChanged('status')) { ... }
     */
    public function wasChanged(string ...$properties): bool
    {
        if ($properties === []) {
            return $this->savedChanges !== [];
        }
        $map = ModelMap::of(static::class);
        foreach ($properties as $name) {
            self::column($map, $name, 'wasChanged');
            if (in_array($name, $this->savedChanges, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The changes save() would write, by property, with their new values.
     *
     * @return array<string, mixed>
     */
    public function dirty(): array
    {
        $map = ModelMap::of(static::class);
        $values = $map->values($this);
        return $this->storedValues === null ? $values : array_intersect_key($values, $this->changes($map, $values));
    }

    /**
     * A column's value as it was read or last saved, before the changes since.
     */
    public function original(string $property): mixed
    {
        $map = ModelMap::of(static::class);
        $field = self::column($map, $property, 'original');
        if ($this->storedValues === null) {
            throw new \LogicException(static::class . '::original() has nothing for a new model; save it first.');
        }
        if (!array_key_exists($property, $this->storedValues)) {
            throw new \LogicException(
                static::class
                . "::original('{$property}') has no value: the query did not read it; leave it out of except(), or name it in select().",
            );
        }
        $stored = $this->storedValues[$property];
        // A cast's object is kept as the value it writes, so that a change made inside it shows.
        $type = new \ReflectionProperty($this, $property)->getType();
        $object = !$type instanceof \ReflectionNamedType || !$type->isBuiltin();
        return $field->cast !== null && $object && $stored !== null ? $field->fromColumn($stored) : $stored;
    }

    /**
     * What changed since the model was read or saved, by property, as snapshots.
     *
     * @param array<string, mixed> $values The model's initialised columns.
     * @return array<string, mixed>
     */
    private function changes(ModelMap $map, array $values): array
    {
        $changed = [];
        $stored = $this->storedValues ?? [];
        foreach ($values as $name => $value) {
            $field = $map->fields[$name];
            $snapshot = $map->snapshot($field, $value);
            $same =
                array_key_exists($name, $stored)
                && (
                    $value instanceof \DateTimeInterface && $field->cast === null
                        ? ($snapshot <=> $stored[$name]) === 0
                        : $snapshot === $stored[$name]
                );
            if (!$same) {
                $changed[$name] = $snapshot;
            }
        }
        return $changed;
    }

    /**
     * Assigns values given to save(), all or none.
     *
     * @param array<string, mixed> $values
     */
    private function fill(ModelMap $map, array $values): void
    {
        foreach ($values as $name => $_) {
            $field = self::column($map, (string) $name, 'save');
            if ($map->restricted($field->property)) {
                throw new \LogicException(
                    static::class
                    . "::save() cannot assign \${$name}, which is private(set) or protected(set); assign it as the class allows.",
                );
            }
        }
        $before = [];
        try {
            foreach ($values as $name => $value) {
                $before[$name] = $map->initialized($this, $name) ? [$map->value($this, $name)] : null;
                // Assigned as the application would, so that a set hook runs and PHP checks the type.
                // @mago-expect analysis:string-member-selector
                $this->{$name} = $value;
            }
        } catch (\TypeError $error) {
            foreach ($before as $name => $was) {
                $was === null ? $map->forget($this, $name) : $map->assign($this, $name, $was[0]);
            }
            throw $error;
        }
    }

    /**
     * A property named to a method that takes the model's columns.
     */
    private static function column(ModelMap $map, string $property, string $method): Field
    {
        return (
            $map->fields[$property] ?? throw new \LogicException(
                static::class
                . "::{$method}() names \"{$property}\", which is not one of its columns; name "
                . implode(', ', array_keys($map->fields))
                . '.',
            )
        );
    }

    /**
     * Points a BelongsTo or MorphTo at another model, or at none with null: its
     * key column, and a MorphTo's type column, take the model's key and morph
     * name, and the relation holds the model. save() writes the columns.
     *
     *     $comment->associate('commentable', $post)->save();
     */
    public function associate(string $relation, ?self $model): static
    {
        $map = ModelMap::of(static::class);
        $declared = $map->relation($relation);
        $attribute = $declared->attribute;
        if (!$attribute instanceof BelongsTo && !$attribute instanceof MorphTo) {
            throw new \LogicException(
                "{$declared->where} is not a BelongsTo or a MorphTo; associate() points this model at its owner, so save the related model with this one's key instead.",
            );
        }
        $columns = $attribute instanceof MorphTo ? [$attribute->type, $attribute->id] : [$attribute->foreignKey];
        if ($model === null) {
            foreach ($columns as $column) {
                if (!$map->columns[$column]->nullable) {
                    throw new \LogicException(
                        "{$declared->where} cannot point at none: {$map->columns[$column]->property} is not nullable.",
                    );
                }
            }
            if (!$declared->nullable) {
                throw new \LogicException("{$declared->where} cannot point at none; declare it nullable.");
            }
            foreach ($columns as $column) {
                $map->assign($this, $map->columns[$column]->property, null);
            }
            $this->{$relation} = null;
            return $this;
        }
        if ($attribute instanceof MorphTo) {
            $target = $declared->morphTargets()[ModelMap::of($model::class)->morph] ?? null;
            if ($target === null || $target->class !== $model::class) {
                throw new \LogicException(
                    "{$declared->where} cannot point at a "
                    . $model::class
                    . '; it belongs to one of '
                    . implode(', ', $declared->targets)
                    . '.',
                );
            }
            $owner = $target->requireKey();
            $local = $map->columns[$attribute->id];
        } else {
            [$related, $local, $owner] = $declared->keys($map);
            if ($model::class !== $related->class) {
                throw new \LogicException(
                    "{$declared->where} cannot point at a " . $model::class . "; it belongs to a {$related->class}.",
                );
            }
            $target = $related;
        }
        if (!$model->stored() || !$target->initialized($model, $owner->property)) {
            throw new \LogicException(
                "{$declared->where} can point only at a stored "
                . $model::class
                . " with its {$owner->property}; save it first.",
            );
        }
        // Every check is made before anything is assigned: a refused association leaves the model as it was.
        if ($attribute instanceof MorphTo) {
            $map->assign($this, $map->columns[$attribute->type]->property, $target->morph);
        }
        $map->assign($this, $local->property, $target->value($model, $owner->property));
        $this->{$relation} = $model;
        return $this;
    }

    /**
     * Links this model to related models of a many-to-many relation, plain or
     * polymorphic, by their keys; a link already there is left as it is.
     *
     *     $post->attach('tags', [$php->id]);
     *
     * @param list<int|string> $ids
     */
    public function attach(string $relation, array $ids): static
    {
        Pivots::change($this, $relation, 'attach', $ids);
        return $this;
    }

    /**
     * Removes the links of a many-to-many relation to these related models, and no other.
     *
     * @param list<int|string> $ids
     */
    public function detach(string $relation, array $ids): static
    {
        Pivots::change($this, $relation, 'detach', $ids);
        return $this;
    }

    /**
     * Makes a many-to-many relation's links exactly these, in one transaction:
     * the missing are added and the others removed. sync('tags', []) removes them all.
     *
     * @param list<int|string> $ids
     */
    public function sync(string $relation, array $ids): static
    {
        Pivots::change($this, $relation, 'sync', $ids);
        return $this;
    }

    /**
     * What a #[MorphTo] type column holds for this model: its table's name, or #[Table(morph: ...)].
     */
    public static function morphName(): string
    {
        return ModelMap::of(static::class)->morph;
    }

    /**
     * What an insert of this model writes, and what Tide fills in for it.
     *
     * @param array<string, mixed> $values The model's initialised columns, by property.
     * @return array{array<string, mixed>, bool, array<string, mixed>, array<string, bool>}
     *     The columns to write, whether the key was given, the times Tide keeps, and whether each was set before.
     */
    private function insertion(ModelMap $map, Field $key, array $values): array
    {
        // Zero is what an int property holds before the database numbers the row; MySQL takes it as a request for a number too.
        if (($values[$key->property] ?? null) === 0) {
            unset($values[$key->property]);
        }
        $givenKey = array_key_exists($key->property, $values);
        if (!$givenKey && $key->type === 'string') {
            throw new \LogicException(
                static::class . "::\${$key->property} is a string key; give it a value before save().",
            );
        }
        // The times #[Timestamps] keeps, where the application gave none.
        $stamps = $before = [];
        foreach (array_filter([$map->createdAt, $map->updatedAt]) as $stamp) {
            if (($values[$stamp->property] ?? null) !== null) {
                continue;
            }
            $before[$stamp->property] = array_key_exists($stamp->property, $values);
            $stamps[$stamp->property] = $values[$stamp->property] = Tide::now();
        }
        // What Tide fills in, it takes back if the transaction is rolled back, and PHP cannot make a hooked
        // property uninitialised again: refused before anything is written, not found out on a retry.
        foreach ([...($givenKey ? [] : [$key->property => false]), ...$before] as $name => $wasSet) {
            if (!$wasSet && $map->hooked($name)) {
                throw new \LogicException(
                    static::class
                    . "::\${$name} has a hook, and Tide fills it in on insert and must be able to take it back if the transaction is rolled back, which PHP cannot do for a hooked property; give it a value before save(), or declare it without hooks.",
                );
            }
        }
        $written = [];
        foreach ($values as $name => $value) {
            // Only what has a value is written: an uninitialised property is left to the database's default, and
            // null is written as NULL, so that the model says what the row holds.
            $field = $map->fields[$name];
            $written[$field->column] = $field->toColumn($value);
        }
        if ($written === []) {
            throw new \LogicException(static::class
            . '::save() has no value to write; give at least one column a value before saving.');
        }
        return [$written, $givenKey, $stamps, $before];
    }

    /**
     * The model after its row was inserted: its times and key filled in, stored, and
     * made new again if the transaction is rolled back.
     *
     * @param array<string, mixed> $stamps
     * @param array<string, bool> $before
     */
    private function inserted(
        ModelMap $map,
        Field $key,
        Connection $connection,
        bool $givenKey,
        array $stamps,
        array $before,
        int|string|null $id,
    ): void {
        // Undone, the key the database gave and the times Tide wrote are forgotten too.
        $forget = $givenKey ? [] : [$key->property => false];
        $this->undoneBy($map, $connection, null, [...$forget, ...$before]);
        foreach ($stamps as $name => $value) {
            $map->assign($this, $name, $value);
        }
        if (!$givenKey) {
            $map->assign($this, $key->property, $key->fromColumn($id));
        }
        $stored = [];
        foreach ($map->values($this) as $name => $value) {
            $stored[$name] = $map->snapshot($map->fields[$name], $value);
        }
        $this->storedValues = $stored;
        $this->savedChanges = array_keys($stored);
    }

    public function delete(): void
    {
        $map = ModelMap::of(static::class);
        $key = $map->requireKey();
        if ($this->storedValues === null) {
            throw new \LogicException(static::class . '::delete() needs a stored model; save it before deleting it.');
        }
        $connection = Tide::database($map->database)->current();
        $connection->table($map->table)->where($key->column, $this->storedValues[$key->property])->delete();
        $this->undoneBy($map, $connection, $this->storedValues);
        $this->storedValues = null;
        $this->savedChanges = [];
    }

    /**
     * If the transaction a write ran in is rolled back, the model is again
     * what the database holds: new, or stored with the values it had, so
     * that running the transaction again writes it again. What Tide itself
     * put in a property, a generated key or a kept time, goes back to what
     * it was; what the application assigned stays.
     *
     * @param array<string, mixed>|null $before The stored values before the write.
     * @param array<string, bool|array{mixed}> $restore Per property Tide filled: false or true for
     *     uninitialised or null before, or the value it held, in a one-item list.
     */
    private function undoneBy(ModelMap $map, Connection $connection, ?array $before, array $restore = []): void
    {
        $changes = $this->savedChanges;
        $connection->afterRollback(function () use ($map, $before, $restore, $changes): void {
            $this->storedValues = $before;
            $this->savedChanges = $changes;
            foreach ($restore as $name => $was) {
                match (true) {
                    $was === false => $map->forget($this, $name),
                    $was === true => $map->assign($this, $name, null),
                    default => $map->assign($this, $name, $was[0]),
                };
            }
        });
    }

    public function refresh(): static
    {
        $map = ModelMap::of(static::class);
        $key = $map->requireKey();
        if ($this->storedValues === null) {
            throw new \LogicException(static::class
            . '::refresh() needs a stored model; save it before refreshing it.');
        }
        /** @var int|string $id */
        $id = $this->storedValues[$key->property];
        $fresh = static::query()->find($id);
        if ($fresh === null) {
            throw new RowGone(static::class, $id);
        }
        $values = $map->values($fresh);
        foreach ($map->fields as $name => $_) {
            $map->assign($this, $name, $values[$name]);
        }
        $this->storedValues = $fresh->storedValues;
        $this->savedChanges = [];
        foreach ($map->relations as $name => $_) {
            unset($this->{$name});
        }
        return $this;
    }

    public function stored(): bool
    {
        return $this->storedValues !== null;
    }

    /**
     * @return ModelQuery<Model>
     */
    public function related(string $relation): ModelQuery
    {
        $map = ModelMap::of(static::class);
        $map->requireKey();
        if (!$this->stored()) {
            throw new \LogicException(static::class . '::related() needs a stored model; save it first.');
        }
        return Relations::query($map->query(Tide::database($map->database)), $this, $map->relation($relation));
    }

    public function jsonSerialize(): array
    {
        $json = ModelMap::of(static::class)->visibleValues($this);
        foreach ($json as $name => $value) {
            if (!$value instanceof \DateTimeInterface) {
                continue;
            }
            $json[$name] = $this->serializeDate($value);
        }
        return $json;
    }

    /**
     * How a date of this model is written in JSON: ISO 8601 with its offset unless the model says
     * otherwise, as an API that gives times as the database holds them does:
     *
     *     protected function serializeDate(\DateTimeInterface $date): string
     *     {
     *         return $date->format('Y-m-d H:i:s');
     *     }
     */
    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->format(\DateTimeInterface::ATOM);
    }
}
