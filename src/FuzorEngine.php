<?php

declare(strict_types=1);

namespace Fuzor\Scout;

use Fuzor\Exceptions\QueryException;
use Fuzor\FacetExclude;
use Fuzor\FacetOrder;
use Fuzor\FacetRange;
use Fuzor\FacetSearchQuery;
use Fuzor\FacetSearchResult;
use Fuzor\Filter;
use Fuzor\Index;
use Fuzor\SchemaConfig;
use Fuzor\SearchOptions;
use Fuzor\SearchResult;
use Fuzor\Sort;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\LazyCollection;
use Laravel\Scout\Builder as ScoutBuilder;
use Laravel\Scout\Engines\Engine;
use Laravel\Scout\Exceptions\NotSupportedException;
use Laravel\Scout\Jobs\RemoveableScoutCollection;

/**
 * The Scout engine. Fuzor's own result (SearchResult) is the raw result it returns.
 *
 * get(), cursor(), keys() and the Builder's paginate() read only what the models need from the index
 * (their keys, and the fields to highlight or crop); raw() and a withRawResults() callback get whole
 * documents.
 */
final class FuzorEngine extends Engine
{
    private const string SOFT_DELETED = '__soft_deleted';

    /** Fields of the engine's own, never copied onto a model as search metadata nor indexed from it. */
    private const array INTERNAL_FIELDS = [
        IndexDefinition::KEY_FIELD   => true,
        IndexDefinition::INFIX_FIELD => true,
        self::SOFT_DELETED           => true,
    ];

    /** Metadata a search leaves on its models, which must not be indexed when they are saved. */
    private const array RESULT_METADATA = [
        '_formatted'           => true,
        '_rankingScoreDetails' => true,
    ] + self::INTERNAL_FIELDS;

    /** @var array<string, true>|null Names of the SearchOptions arguments. */
    private ?array $optionNames = null;

    public function __construct(private readonly IndexManager $indexes, private readonly bool $softDelete = false)
    {
    }

    /** The open index of a model, created when there is none. */
    public function index(Model $model, ?string $name = null): Index
    {
        $searchable = new SearchableModel($model);

        return $this->indexes->open(
            $name ?? $searchable->searchableAs(),
            $searchable->definition(),
            $this->schema($searchable),
        );
    }

    /**
     * Index the models. Inside a database transaction the write waits for the commit, and a rollback
     * drops it: the index never holds what the database does not.
     *
     * @param Collection<int, Model> $models
     */
    public function update($models): void
    {
        $first = $models->first();
        if ($first === null) {
            return;
        }

        $model     = new SearchableModel($first);
        $documents = $this->documents($models, $model->definition());
        if ($documents !== []) {
            $keys = array_values(array_map(SearchableModel::keyOf(...), $models->all()));
            $upsert = static fn(Index $index) => $index->upsert($documents);
            $this->afterCommit($model, fn() => $this->write($model, $keys, $upsert));
        }
    }

    /** @param Collection<int, Model> $models */
    public function delete($models): void
    {
        $first = $models->first();
        if ($first === null) {
            return;
        }

        $model = new SearchableModel($first);
        // A queued removal carries models with nothing but their key.
        $keys = [];
        foreach ($models as $removed) {
            $key    = $models instanceof RemoveableScoutCollection ? $removed->getAttribute($model->keyName()) : null;
            $keys[] = is_int($key) || is_string($key) ? $key : SearchableModel::keyOf($removed);
        }

        $ids = array_map(self::documentId(...), $keys);
        $remove = static fn(Index $index) => $index->delete(...$ids);
        $this->afterCommit($model, fn() => $this->write($model, $keys, $remove));
    }

    /** @param ScoutBuilder<covariant Model> $builder */
    public function search(ScoutBuilder $builder): SearchResult
    {
        $request = new SearchRequest($builder);

        return $this->perform($request, self::limit($request));
    }

    /**
     * @param ScoutBuilder<covariant Model> $builder
     * @param int $perPage
     * @param int $page
     */
    public function paginate(ScoutBuilder $builder, $perPage, $page): SearchResult
    {
        return $this->perform(new SearchRequest($builder), [
            'limit'  => $perPage,
            'offset' => (max(1, $page) - 1) * $perPage,
        ], $builder instanceof Builder && $builder->modelsOnly);
    }

    /**
     * @param ScoutBuilder<covariant Model> $builder
     * @return Collection<int, Model>
     */
    public function get(ScoutBuilder $builder): Collection
    {
        $request = new SearchRequest($builder);
        $results = $this->perform($request, self::limit($request), $builder->afterRawSearchCallback === null);

        return $this->map($builder, self::afterRawSearch($builder, $results), $builder->model);
    }

    /**
     * @param ScoutBuilder<covariant Model> $builder
     * @return LazyCollection<int, Model>
     */
    public function cursor(ScoutBuilder $builder): LazyCollection
    {
        $request = new SearchRequest($builder);
        $results = $this->perform($request, self::limit($request), $builder->afterRawSearchCallback === null);

        return $this->lazyMap($builder, self::afterRawSearch($builder, $results), $builder->model);
    }

    /**
     * @param ScoutBuilder<covariant Model> $builder
     * @return BaseCollection<int, int|string>
     */
    public function keys(ScoutBuilder $builder): BaseCollection
    {
        $request = new SearchRequest($builder);

        return $this->mapIds($this->perform($request, self::limit($request), true));
    }

    /**
     * @param ScoutBuilder<covariant Model> $builder
     * @param int|null                      $limit null: Fuzor's default.
     */
    public function searchFacet(
        ScoutBuilder $builder,
        string $field,
        string $value,
        ?int $limit,
        FacetOrder $order,
    ): FacetSearchResult {
        $request = new SearchRequest($builder);
        $this->checkFields($request->model, [$field], []);
        $query = new \ReflectionClass(FacetSearchQuery::class)->newInstanceArgs([
            'facetName'         => $field,
            'facetQuery'        => $value,
            'q'                 => $request->query,
            'filter'            => $this->filter($request),
            'sortFacetValuesBy' => $order,
            ...($limit === null ? [] : ['limit' => $limit]),
        ]);

        return $this->guarded($request, static fn(Index $index): FacetSearchResult => $index->facetSearch($query));
    }

    /**
     * @param SearchResult $results
     * @return BaseCollection<int, int|string>
     */
    public function mapIds($results): BaseCollection
    {
        return new BaseCollection(self::keysOf($results));
    }

    /**
     * @param ScoutBuilder<covariant Model> $builder
     * @param SearchResult                  $results
     * @param Model                         $model
     * @return Collection<int, Model>
     */
    public function map(ScoutBuilder $builder, $results, $model): Collection
    {
        if ($results->hitsCount === 0) {
            return $model->newCollection();
        }

        $keys = self::keysOf($results);
        $rows = [];
        foreach (new SearchableModel($model)->modelsByKeys($builder, $keys) as $row) {
            $rows[SearchableModel::keyOf($row)] = $row;
        }

        $models = [];
        foreach ($keys as $position => $key) {
            // A row deleted from the database behind Scout's back is still in the index.
            if (isset($rows[$key])) {
                $models[] = self::withMetadata($rows[$key], $results->hits[$position]);
            }
        }

        return $model->newCollection($models);
    }

    /**
     * @param ScoutBuilder<covariant Model> $builder
     * @param SearchResult                  $results
     * @param Model                         $model
     * @return LazyCollection<int, Model>
     */
    public function lazyMap(ScoutBuilder $builder, $results, $model): LazyCollection
    {
        if ($results->hitsCount === 0) {
            return LazyCollection::empty();
        }

        $keys      = self::keysOf($results);
        $positions = array_flip($keys);

        return new SearchableModel($model)->queryByKeys($builder, $keys)->cursor()
            ->filter(static fn(Model $m): bool => isset($positions[SearchableModel::keyOf($m)]))
            ->sortBy(static fn(Model $m): int => $positions[SearchableModel::keyOf($m)])
            ->map(static fn(Model $m): Model => self::withMetadata(
                $m,
                $results->hits[$positions[SearchableModel::keyOf($m)]],
            ))
            ->values();
    }

    /** @param SearchResult $results */
    public function getTotalCount($results): int
    {
        return $results->totalHits;
    }

    /** @param Model $model */
    public function flush($model): void
    {
        $this->indexes->clear(new SearchableModel($model)->indexableAs());
    }

    /**
     * @param string               $name
     * @param array<string, mixed> $options
     */
    public function createIndex($name, array $options = []): never
    {
        // The fields come from the model, which Scout does not pass.
        throw new NotSupportedException(
            'Fuzor indexes are created on first use, or with: php artisan fuzor:rebuild "App\Models\Model".',
        );
    }

    /** @param string $name */
    public function deleteIndex($name): void
    {
        $this->indexes->delete($name);
    }

    /** For scout:delete-all-indexes. */
    public function deleteAllIndexes(): void
    {
        foreach ($this->indexes->names() as $name) {
            if (str_starts_with($name, config()->string('scout.prefix', ''))) {
                $this->indexes->delete($name);
            }
        }
    }

    /**
     * Build a new index from the database and switch to it when it is complete. Searches go on
     * against the old one, and models saved meanwhile are in the new one too.
     *
     * @param \Closure(int): void|null $progress Called with the number of models read so far.
     * @param int<1, max>              $chunk    Models read from the database at a time.
     * @param bool                     $wait     Wait for a rebuild that is running instead of throwing.
     * @return int Number of documents in the new index.
     * @throws RebuildInProgress
     */
    public function rebuild(Model $model, ?\Closure $progress = null, int $chunk = 500, bool $wait = false): int
    {
        $searchable = new SearchableModel($model);
        $definition = $searchable->definition();
        $keyColumn  = $model->qualifyColumn($searchable->keyName());
        $count      = 0;

        $documents = function () use ($searchable, $definition, $keyColumn, $progress, $chunk, &$count): \Generator {
            $read = 0;
            $rows = $searchable->allSearchableQuery()->lazyById($chunk, $keyColumn, $searchable->keyName());
            foreach ($rows->chunk($chunk) as $models) {
                foreach ($this->current($searchable, $models->all(), $definition) as $document) {
                    $count++;
                    yield $document;
                }
                $read += $models->count();
                $progress?->__invoke($read);
            }
        };

        $this->indexes->rebuild(
            $searchable->indexableAs(),
            $definition,
            $this->schema($searchable),
            static fn(Index $new) => $new->insert($documents()),
            function (Index $new, array $keys) use ($searchable, $definition, $keyColumn, $chunk, &$count): void {
                $this->replay($searchable, $definition, $keyColumn, $chunk, $new, $keys);
                $count = $new->count();
            },
            $wait,
        );

        return $count;
    }

    /**
     * Give the new index the current state of models written while it was built.
     *
     * @param int<1, max>      $chunk
     * @param list<int|string> $keys
     */
    private function replay(
        SearchableModel $model,
        IndexDefinition $definition,
        string $keyColumn,
        int $chunk,
        Index $new,
        array $keys,
    ): void {
        foreach (array_chunk($keys, $chunk) as $part) {
            $models    = $model->allSearchableQuery()->whereIn($keyColumn, $part)->get()->all();
            $documents = $this->current($model, $models, $definition);
            $kept      = [];
            foreach ($documents as $document) {
                $kept[self::documentId(is_int($document['id']) ? $document['id'] : 0)] = true;
            }
            $gone = array_filter(
                array_map(self::documentId(...), $part),
                static fn(int $id): bool => !isset($kept[$id]),
            );
            $new->upsert($documents);
            $new->delete(...array_values($gone));
        }
    }

    /** Whether the model's index is missing or was built with another definition. */
    public function needsRebuild(Model $model): bool
    {
        $searchable = new SearchableModel($model);
        $name       = $searchable->indexableAs();

        return !$this->indexes->exists($name)
            || $this->indexes->isOutdated($name, $this->schema($searchable), $searchable->definition());
    }

    /** @return array<string, int> */
    private static function limit(SearchRequest $request): array
    {
        return $request->limit === null ? [] : ['limit' => $request->limit];
    }

    /**
     * @param ScoutBuilder<covariant Model> $builder
     */
    private static function afterRawSearch(ScoutBuilder $builder, SearchResult $results): SearchResult
    {
        $results = $builder->applyAfterRawSearchCallback($results);

        return $results instanceof SearchResult
            ? $results
            : throw new \UnexpectedValueException('A withRawResults() callback must return the Fuzor result, or null.');
    }

    /**
     * @param array<string, int> $page
     * @param bool $modelsOnly Read only what the models need from the documents.
     */
    private function perform(SearchRequest $request, array $page, bool $modelsOnly = false): SearchResult
    {
        $this->checkOptions($request->builder->options);

        $model   = $request->model;
        $options = [...$request->options, ...$page];
        $options['filter'] = $this->filter($request);
        if ($request->orders !== []) {
            $options['sort'] = array_map(
                static fn(array $order): Sort => Sort::fromString("{$order['column']}:{$order['direction']}"),
                $request->orders,
            );
        }
        $this->checkFields(
            $model,
            [
                ...$request->fieldsOption('facets'),
                ...$request->fieldsOption('facetStatsOnly'),
                ...$request->fieldsOption('distinct'),
            ],
            array_column($request->orders, 'column'),
        );
        $options['attributesToRetrieve'] = $this->retrieval($request, $modelsOnly);
        $browseByKey = trim($request->query) === '' && !isset($options['sort']) && !$model->hasIntegerKey();

        $search = static function (Index $index) use ($request, $options, $browseByKey): SearchResult {
            // Newest first, as Scout's database engine: an empty query lists by key, descending.
            if ($browseByKey && in_array(IndexDefinition::KEY_FIELD, $index->sortableAttributes, true)) {
                $options['sort'] = [Sort::desc(IndexDefinition::KEY_FIELD)];
            }
            $options  = new \ReflectionClass(SearchOptions::class)->newInstanceArgs($options);
            $callback = $request->builder->callback;
            $result   = match (true) {
                $callback !== null => $callback($index, $request->query, $options),
                $request->boolean  => $index->searchBoolean($request->query, $options),
                default            => $index->search($request->query, $options),
            };

            return $result instanceof SearchResult
                ? $result
                : throw new \UnexpectedValueException('A search callback must return the Fuzor SearchResult.');
        };
        $result = $this->guarded($request, $search);

        if ($request->builder instanceof Builder) {
            $request->builder->remember($result);
        }

        return $result;
    }

    /**
     * The document fields a search reads: what was asked for, else (for models) only what the models
     * need. A string key is read from the document, so it is always among them.
     *
     * @return list<string>|null
     */
    private function retrieval(SearchRequest $request, bool $modelsOnly): ?array
    {
        $key = $request->model->hasIntegerKey() ? [] : [IndexDefinition::KEY_FIELD];
        if (isset($request->options['attributesToRetrieve'])) {
            return [...$request->fieldsOption('attributesToRetrieve'), ...$key];
        }
        if (!$modelsOnly) {
            return null;
        }
        $formatted = [
            ...$request->fieldsOption('attributesToHighlight'),
            ...$request->fieldsOption('attributesToCrop'),
        ];

        return in_array('*', $formatted, true) ? null : [...$formatted, ...$key];
    }

    /**
     * Run a search, and when it fails on a field the index file lacks, say what to do about it.
     *
     * @template T
     * @param \Closure(Index): T $search
     * @return T
     */
    private function guarded(SearchRequest $request, \Closure $search): mixed
    {
        $model = $request->model;
        try {
            return $search($this->index($model->model, $request->index));
        } catch (QueryException $e) {
            if (!$this->indexes->hasOtherSchema($request->index, $this->schema($model))) {
                throw $e;
            }
            throw new OutdatedIndex(sprintf(
                'The index of %s was built with another definition. Run: php artisan fuzor:rebuild "%1$s". (%s)',
                $model->model::class,
                $e->getMessage(),
            ), previous: $e);
        }
    }

    /** @param array<mixed> $options */
    private function checkOptions(array $options): void
    {
        if ($this->optionNames === null) {
            $parameters        = new \ReflectionMethod(SearchOptions::class, '__construct')->getParameters();
            $this->optionNames = array_fill_keys(array_map(static fn($p): string => $p->getName(), $parameters), true);
        }
        foreach (array_keys($options) as $name) {
            if (!isset($this->optionNames[$name])) {
                throw new \InvalidArgumentException(sprintf(
                    "Unknown search option '%s' in options(); the options are those of Fuzor\\SearchOptions: %s.",
                    $name,
                    implode(', ', array_keys($this->optionNames)),
                ));
            }
        }
    }

    /**
     * Check the fields of a search against the model's definition, so a missing one is named the
     * Laravel way. A field the definition has and the index file lacks is left to Fuzor: that is an
     * outdated index (guarded()).
     *
     * @param list<string> $filterable Fields the search filters or counts on.
     * @param list<string> $sortable
     */
    private function checkFields(SearchableModel $model, array $filterable, array $sortable): void
    {
        $definition = $model->definition();
        $own        = $this->engineFields($model);
        foreach (
            [
                'filterable' => array_diff($filterable, $definition->filterable, $own['filterable']),
                'sortable'   => array_diff($sortable, $definition->sortable, $own['sortable']),
            ] as $list => $fields
        ) {
            if ($fields !== []) {
                $class = $model->model::class;
                throw new QueryException(sprintf(
                    "%s has no %s field '%s'. %s, then run: php artisan fuzor:rebuild \"%s\".",
                    $class,
                    $list,
                    reset($fields),
                    $model->hasDefinition()
                        ? "List it in the \${$list} fields of {$class}::fuzorIndex()"
                        : "Use Fuzor\\Scout\\Searchable and list it in the \${$list} fields of fuzorIndex()",
                    $class,
                ));
            }
        }
    }

    /**
     * Every condition of the builder as one filter. Conditions stay apart at the top level, where
     * Fuzor counts a facet without the condition on its own field.
     */
    private function filter(SearchRequest $request): Filter
    {
        $entries = [];
        $model   = $request->model->model;
        /** @var array<string, array{gte?: float, lte?: float, gt?: float, lt?: float}> $ranges */
        $ranges = [];
        $key    = $request->model->hasIntegerKey() ? null : $request->model->keyName();
        $field  = static fn(string $name): string => $name === $key ? IndexDefinition::KEY_FIELD : $name;
        $fields = [];

        foreach ($request->wheres as ['field' => $name, 'operator' => $operator, 'value' => $value]) {
            $fields[] = $field($name);
            $bound    = ['>=' => 'gte', '<=' => 'lte', '>' => 'gt', '<' => 'lt'][$operator] ?? null;
            if ($bound !== null) {
                $number = Value::number($name, $value);
                $known  = $ranges[$field($name)][$bound] ?? $number;
                $ranges[$field($name)][$bound] = $bound[0] === 'g' ? max($known, $number) : min($known, $number);
                continue;
            }
            $one       = Value::filter($name, $value, self::hasNumber($model, $name));
            $entries[] = [$field($name) => match ($operator) {
                '=', '=='  => $one,
                '!=', '<>' => new FacetExclude($one),
                default    => throw new \InvalidArgumentException("Fuzor has no filter operator '{$operator}'."),
            }];
        }
        // One range per field, so its own facet counts still ignore it.
        foreach ($ranges as $name => $bounds) {
            $entries[] = [$name => new FacetRange(...$bounds)];
        }

        foreach ($request->whereIns as $name => $values) {
            $fields[]  = $field($name);
            $values    = Value::filterList($name, $values, self::hasNumber($model, $name));
            $entries[] = $values === [] ? Filter::any() : [$field($name) => $values];
        }
        foreach ($request->whereNotIns as $name => $values) {
            $fields[]  = $field($name);
            $values    = Value::filterList($name, $values, self::hasNumber($model, $name));
            $entries[] = [$field($name) => new FacetExclude($values)];
        }

        foreach ($request->filters as $filter) {
            if ($filter instanceof Filter) {
                $entries[] = $filter;
            } else {
                $entries[] = self::normalizeMap($model, $filter);
                array_push($fields, ...array_keys($filter));
            }
        }
        $this->checkFields($request->model, $fields, []);

        $filter = $request->options['filter'] ?? null;
        if ($filter instanceof Filter) {
            $entries[] = $filter;
        } elseif (is_array($filter)) {
            $entries[] = self::normalizeMap($model, $filter);
        }

        return Filter::all(...$entries);
    }

    /**
     * @param array<mixed> $map
     * @return array<string, string|int|float|FacetRange|FacetExclude|list<string|int|float>>
     */
    private static function normalizeMap(Model $model, array $map): array
    {
        $normalized = [];
        foreach ($map as $field => $value) {
            $field = (string) $field;
            $value = $value instanceof BaseCollection ? $value->all() : $value;
            if ($value instanceof FacetRange || $value instanceof FacetExclude) {
                $normalized[$field] = $value;
            } elseif (is_array($value)) {
                $normalized[$field] = Value::filterList($field, $value, self::hasNumber($model, $field));
            } else {
                $normalized[$field] = Value::filter($field, $value, self::hasNumber($model, $field));
            }
        }

        return $normalized;
    }

    /**
     * The documents of the models that belong in the index, as scout:import would send them.
     *
     * @param array<mixed> $models
     * @return list<array<string, mixed>>
     */
    private function current(SearchableModel $model, array $models, IndexDefinition $definition): array
    {
        $kept = [];
        foreach ($models as $row) {
            if ($row instanceof Model && new SearchableModel($row)->shouldBeSearchable()) {
                $kept[] = $row;
            }
        }

        return $kept === [] ? [] : $this->documents($model->makeSearchableUsing(new Collection($kept)), $definition);
    }

    /**
     * @param iterable<Model> $models
     * @return list<array<string, mixed>>
     */
    private function documents(iterable $models, IndexDefinition $definition): array
    {
        $documents = [];
        foreach ($models as $model) {
            $searchable = new SearchableModel($model);
            $fields     = $searchable->toSearchableArray();
            if ($fields !== []) {
                $documents[] = $this->document($searchable, $fields, $definition);
            }
        }

        return $documents;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function document(SearchableModel $model, array $fields, IndexDefinition $definition): array
    {
        $facets   = array_flip([...$definition->filterable, ...$definition->sortable]);
        $document = [];
        foreach ([...$fields, ...array_diff_key($model->metadata(), self::RESULT_METADATA)] as $field => $value) {
            // A decimal cast gives a string, which no range would match.
            $isFacet = isset($facets[$field]);
            if ($isFacet && is_string($value) && is_numeric($value) && self::hasNumber($model->model, $field)) {
                $value = (float) $value;
            }
            $document[$field] = $isFacet ? Value::facet($value) : Value::normalize($value);
        }
        if ($this->tracksTrashed($model)) {
            $document[self::SOFT_DELETED] = (int) $model->trashed();
        }

        if ($definition->infix !== []) {
            $document[IndexDefinition::INFIX_FIELD] = Infix::endings(
                array_intersect_key($document, array_flip($definition->infix)),
                $definition->infixMinLength,
            );
        }

        $key = $model->key();
        $document[$model->keyName()] = $key;
        if (!$model->hasIntegerKey()) {
            $document[IndexDefinition::KEY_FIELD] = (string) $key;
        }
        $document['id'] = self::documentId($key);

        return $document;
    }

    /**
     * Fuzor's document IDs are integers: an integer key is used as it is, any other key (a UUID, a
     * slug) as 60 bits of its hash, with the key itself in the document.
     */
    private static function documentId(int|string $key): int
    {
        return is_int($key) ? $key : (int) hexdec(substr(hash('sha256', $key), 0, 15));
    }

    /** @return list<int|string> The Scout keys of the hits. */
    private static function keysOf(SearchResult $results): array
    {
        $keys = [];
        foreach ($results->getIds() as $position => $id) {
            $key    = $results->hits[$position][IndexDefinition::KEY_FIELD] ?? $id;
            $keys[] = is_int($key) || is_string($key) ? $key : $id;
        }

        return $keys;
    }

    /** @param array<string, mixed> $hit */
    private static function withMetadata(Model $model, array $hit): Model
    {
        $searchable = new SearchableModel($model);
        foreach ($hit as $key => $value) {
            if (!str_starts_with($key, '_') || isset(self::INTERNAL_FIELDS[$key])) {
                continue;
            }
            if (is_array($value)) {
                $value = array_diff_key($value, self::INTERNAL_FIELDS); // _formatted with '*'
            }
            $searchable->withMetadata($key, $value);
        }

        return $model;
    }

    /** Run $write now, or when the model's database transaction commits. */
    private function afterCommit(SearchableModel $model, \Closure $write): void
    {
        $connection = $model->model->getConnection();
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($write);
        } else {
            $write();
        }
    }

    /**
     * @param list<int|string>      $keys
     * @param \Closure(Index): void $write
     */
    private function write(SearchableModel $model, array $keys, \Closure $write): void
    {
        $this->indexes->write($model->indexableAs(), $model->definition(), $this->schema($model), $keys, $write);
    }

    private function schema(SearchableModel $model): SchemaConfig
    {
        $own = $this->engineFields($model);

        return $model->definition()->schema($own['filterable'], $own['sortable']);
    }

    /** @return array{filterable: list<string>, sortable: list<string>} The model's fields of the engine's own. */
    private function engineFields(SearchableModel $model): array
    {
        $key = $model->hasIntegerKey() ? [] : [IndexDefinition::KEY_FIELD];

        return [
            'filterable' => [...($this->tracksTrashed($model) ? [self::SOFT_DELETED] : []), ...$key],
            'sortable'   => $key,
        ];
    }

    private function tracksTrashed(SearchableModel $model): bool
    {
        return $this->softDelete && in_array(SoftDeletes::class, class_uses_recursive($model->model), true);
    }

    /** Whether the model casts $field to a number: its text is then a number in documents and filters. */
    private static function hasNumber(Model $model, string $field): bool
    {
        return $model->hasCast($field, ['int', 'integer', 'real', 'float', 'double', 'decimal']);
    }
}
