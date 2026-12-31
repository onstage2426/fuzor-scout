<?php

declare(strict_types=1);

namespace Fuzor\Scout;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Builder as ScoutBuilder;

/**
 * Typed access to what Laravel\Scout\Searchable adds to a model, which no interface declares; it
 * checks what the model's methods (often the application's own overrides) return.
 *
 * @internal
 */
final readonly class SearchableModel
{
    public function __construct(public Model $model)
    {
        if (!method_exists($model, 'searchableAs')) {
            throw new \InvalidArgumentException($model::class . ' does not use Laravel\Scout\Searchable.');
        }
    }

    /** The index searches read. */
    public function searchableAs(): string
    {
        return self::string($this->model->searchableAs(), 'searchableAs()');
    }

    /** The index writes go to. */
    public function indexableAs(): string
    {
        return self::string($this->model->indexableAs(), 'indexableAs()');
    }

    public function key(): int|string
    {
        return self::checkedKey($this->model->getScoutKey(), 'getScoutKey()');
    }

    public function keyName(): string
    {
        return self::string($this->model->getScoutKeyName(), 'getScoutKeyName()');
    }

    /** Whether the Scout key is the model's integer key, which is then the document ID itself. */
    public function hasIntegerKey(): bool
    {
        return $this->keyName() === $this->model->getKeyName()
            && in_array($this->model->getScoutKeyType(), ['int', 'integer'], true);
    }

    public function definition(): IndexDefinition
    {
        if (!method_exists($this->model, 'fuzorIndex')) {
            return new IndexDefinition();
        }
        $definition = $this->model->fuzorIndex();

        return $definition instanceof IndexDefinition
            ? $definition
            : throw self::wrong($this->model::class . '::fuzorIndex()', 'an IndexDefinition', $definition);
    }

    public function hasDefinition(): bool
    {
        return method_exists($this->model, 'fuzorIndex');
    }

    /** Whether the model is soft deleted. */
    public function trashed(): bool
    {
        return method_exists($this->model, 'trashed') && (bool) $this->model->trashed();
    }

    public function shouldBeSearchable(): bool
    {
        return (bool) $this->model->shouldBeSearchable();
    }

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        return self::fields($this->model->toSearchableArray(), 'toSearchableArray()');
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        return self::fields($this->model->scoutMetadata(), 'scoutMetadata()');
    }

    public function withMetadata(string $key, mixed $value): void
    {
        $this->model->withScoutMetadata($key, $value);
    }

    /**
     * @param Collection<int, Model> $models
     * @return Collection<int, Model>
     */
    public function makeSearchableUsing(Collection $models): Collection
    {
        return self::collection($this->model->makeSearchableUsing($models), 'makeSearchableUsing()');
    }

    /** @return EloquentBuilder<Model> The query of every model that belongs in the index. */
    public function allSearchableQuery(): EloquentBuilder
    {
        return self::query($this->model::makeAllSearchableQuery(), 'makeAllSearchableQuery()');
    }

    /**
     * @param ScoutBuilder<covariant Model> $builder
     * @param list<int|string>              $keys
     * @return Collection<int, Model>
     */
    public function modelsByKeys(ScoutBuilder $builder, array $keys): Collection
    {
        return self::collection($this->model->getScoutModelsByIds($builder, $keys), 'getScoutModelsByIds()');
    }

    /**
     * @param ScoutBuilder<covariant Model> $builder
     * @param list<int|string>              $keys
     * @return EloquentBuilder<Model>
     */
    public function queryByKeys(ScoutBuilder $builder, array $keys): EloquentBuilder
    {
        return self::query($this->model->queryScoutModelsByIds($builder, $keys), 'queryScoutModelsByIds()');
    }

    /** The Scout key of another model of this class. */
    public static function keyOf(Model $model): int|string
    {
        return self::checkedKey($model->getScoutKey(), 'getScoutKey()');
    }

    private static function string(mixed $value, string $method): string
    {
        return is_string($value) ? $value : throw self::wrong($method, 'a string', $value);
    }

    private static function checkedKey(mixed $value, string $method): int|string
    {
        return is_int($value) || is_string($value) ? $value : throw self::wrong($method, 'an int or a string', $value);
    }

    /** @return array<string, mixed> */
    private static function fields(mixed $value, string $method): array
    {
        if (!is_array($value)) {
            throw self::wrong($method, 'an array of fields by name', $value);
        }
        $fields = [];
        foreach ($value as $name => $field) {
            $fields[(string) $name] = $field;
        }

        return $fields;
    }

    /** @return Collection<int, Model> */
    private static function collection(mixed $value, string $method): Collection
    {
        return $value instanceof Collection
            ? $value->values()
            : throw self::wrong($method, 'an Eloquent collection', $value);
    }

    /** @return EloquentBuilder<Model> */
    private static function query(mixed $value, string $method): EloquentBuilder
    {
        return $value instanceof EloquentBuilder ? $value : throw self::wrong($method, 'an Eloquent query', $value);
    }

    private static function wrong(string $method, string $expected, mixed $value): \UnexpectedValueException
    {
        return new \UnexpectedValueException(
            sprintf('%s must return %s, %s given.', $method, $expected, get_debug_type($value)),
        );
    }
}
