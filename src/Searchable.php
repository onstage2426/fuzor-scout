<?php

declare(strict_types=1);

namespace Fuzor\Scout;

use Fuzor\Index;

/**
 * Scout's Searchable, with the Fuzor builder: facets(), filter(), highlight() and so on.
 *
 * Override fuzorIndex() to say which fields are searchable, filterable and sortable, and
 * toSearchableArray() for what a document holds. Return numbers as numbers there, or give them a
 * cast; dates and enums may be returned as they are.
 */
trait Searchable
{
    use \Laravel\Scout\Searchable {
        search as private scoutSearch;
    }

    /** @var class-string<Builder<static>> */
    protected static string $scoutBuilder = Builder::class;

    /**
     * Search the model's index.
     *
     * @param string                                      $query
     * @param (\Closure(Index, string, \Fuzor\SearchOptions): \Fuzor\SearchResult)|null $callback
     *        Runs the search instead of the engine: given the index, the query and the options.
     * @return Builder<static>
     */
    public static function search($query = '', $callback = null): Builder
    {
        $builder = self::scoutSearch($query, $callback);

        return $builder instanceof Builder
            ? $builder
            : throw new \UnexpectedValueException(static::class . '::$scoutBuilder must be ' . Builder::class . '.');
    }

    public function fuzorIndex(): IndexDefinition
    {
        return new IndexDefinition();
    }

    /**
     * A field as the search that found this model highlighted or cropped it (safe HTML: highlight()
     * and crop() escape the text); null when it did not.
     */
    public function scoutFormatted(string $field): ?string
    {
        $formatted = $this->scoutMetadata()['_formatted'] ?? null;
        $value     = is_array($formatted) ? $formatted[$field] ?? null : null;

        return is_string($value) ? $value : null;
    }

    /** The model's Fuzor index, for what Scout has no method for. Write through Scout, not here. */
    public static function searchIndex(): Index
    {
        return app(FuzorEngine::class)->index(static::query()->getModel());
    }
}
