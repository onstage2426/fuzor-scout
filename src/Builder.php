<?php

declare(strict_types=1);

namespace Fuzor\Scout;

use Fuzor\FacetOrder;
use Fuzor\FacetRange;
use Fuzor\FacetSearchResult;
use Fuzor\Filter;
use Fuzor\MatchingStrategy;
use Fuzor\SearchResult;
use Laravel\Scout\Exceptions\NotSupportedException;

/**
 * Scout's query builder with what Fuzor adds to it.
 *
 *     $search   = Product::search($q)->where('in_stock', true)->facets('brand', 'category');
 *     $products = $search->paginate(24);
 *     $brands   = $search->result()->facetDistribution['brand'];
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 * @extends \Laravel\Scout\Builder<TModel>
 */
class Builder extends \Laravel\Scout\Builder
{
    /** @var array<string, mixed> Named arguments of Fuzor\SearchOptions. */
    public protected(set) array $fuzorOptions = [];

    /** @var list<array<string, mixed>|Filter> */
    public protected(set) array $filters = [];

    public protected(set) bool $boolean = false;

    /** @internal While paginate() runs: the engine reads only what the models need. */
    public protected(set) bool $modelsOnly = false;

    private ?SearchResult $result = null;

    /**
     * A filter map or a Filter tree, combined with the other conditions by AND:
     * filter(Filter::any(['stock' => 0], ['status' => Status::Hidden])).
     *
     * @param array<string, mixed>|Filter $filter
     */
    public function filter(array|Filter $filter): static
    {
        $this->filters[] = $filter;

        return $this;
    }

    /** Values from $from up to $to, both included. */
    public function whereBetween(string $field, mixed $from, mixed $to): static
    {
        return $this->filter([
            $field => FacetRange::between(Value::number($field, $from), Value::number($field, $to)),
        ]);
    }

    /** Count the values of these fields; read them from result()->facetDistribution. */
    public function facets(string ...$fields): static
    {
        return $this->fuzor('facets', $fields);
    }

    /** Only the lowest and highest value of numeric fields: result()->facetStats. */
    public function facetStats(string ...$fields): static
    {
        return $this->fuzor('facetStatsOnly', $fields);
    }

    /** @param FacetOrder|array<string, FacetOrder> $order For every facet, or per field. */
    public function orderFacetsBy(FacetOrder|array $order): static
    {
        return $this->fuzor('sortFacetValuesBy', is_array($order) ? $order : ['*' => $order]);
    }

    /** Which documents a query of several words returns; All requires every word. */
    public function matching(MatchingStrategy $strategy): static
    {
        return $this->fuzor('matchingStrategy', $strategy);
    }

    /** Match the last word as a prefix; on by default. */
    public function asYouType(bool $asYouType = true): static
    {
        return $this->fuzor('asYouType', $asYouType);
    }

    /** Read the query as an AND / OR / NOT expression. */
    public function boolean(bool $boolean = true): static
    {
        $this->boolean = $boolean;

        return $this;
    }

    /** At most $count hits per value of a filterable field. */
    public function distinct(string $field, int $count = 1): static
    {
        return $this->fuzor('distinct', $field)->fuzor('distinctCount', $count);
    }

    /**
     * Mark the matches in these fields, as safe HTML: $model->scoutMetadata()['_formatted']['title'].
     *
     * @param list<string>|string $fields
     */
    public function highlight(array|string $fields, string $preTag = '<mark>', string $postTag = '</mark>'): static
    {
        return $this->fuzor('attributesToHighlight', (array) $fields)
            ->fuzor('highlightPreTag', $preTag)
            ->fuzor('highlightPostTag', $postTag)
            ->fuzor('escapeFormatted', true);
    }

    /**
     * Cut these fields to an excerpt around the matches, as safe HTML, in the same place.
     *
     * @param list<string>|string $fields
     * @param int|null            $length Characters around the matches; null: Fuzor's default.
     */
    public function crop(array|string $fields, ?int $length = null): static
    {
        if ($length !== null) {
            $this->fuzor('cropLength', $length);
        }

        return $this->fuzor('attributesToCrop', (array) $fields)->fuzor('escapeFormatted', true);
    }

    /**
     * The Fuzor result of the last search, run now when there was none: totals, facets, warnings.
     * After get(), paginate() and cursor() its hits hold only what the models needed; raw() gives
     * whole documents.
     */
    public function result(): SearchResult
    {
        return $this->result ?? $this->raw();
    }

    /**
     * The values of a facet that start with $value, counted over this search.
     *
     * @param int|null $limit At most this many values; null: Fuzor's default.
     */
    public function searchFacet(
        string $field,
        string $value = '',
        ?int $limit = null,
        FacetOrder $order = FacetOrder::Alpha,
    ): FacetSearchResult {
        $engine = $this->engine();
        if (!$engine instanceof FuzorEngine) {
            throw new NotSupportedException('The Scout driver is not "fuzor".');
        }

        return $engine->searchFacet($this, $field, $value, $limit, $order);
    }

    /**
     * @param int|null $perPage
     * @param string   $pageName
     * @param int|null $page
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, TModel>
     */
    public function paginate($perPage = null, $pageName = 'page', $page = null)
    {
        return $this->forModels(fn() => parent::paginate($perPage, $pageName, $page));
    }

    /**
     * @param int|null $perPage
     * @param string   $pageName
     * @param int|null $page
     * @return \Illuminate\Contracts\Pagination\Paginator<int, TModel>
     */
    public function simplePaginate($perPage = null, $pageName = 'page', $page = null)
    {
        return $this->forModels(fn() => parent::simplePaginate($perPage, $pageName, $page));
    }

    /** The Fuzor result with whole documents. */
    public function raw(): SearchResult
    {
        $result = parent::raw();

        return $result instanceof SearchResult
            ? $result
            : throw new NotSupportedException('This search uses Fuzor features, but the Scout driver is not "fuzor".');
    }

    /** @internal */
    public function remember(SearchResult $result): void
    {
        $this->result = $result;
    }

    /** Another driver (Scout's collection driver in tests, say) would silently ignore these. */
    protected function engine(): \Laravel\Scout\Engines\Engine
    {
        $engine = parent::engine();
        if (!$engine instanceof \Laravel\Scout\Engines\Engine) {
            throw new NotSupportedException('The Scout driver gave no engine.');
        }
        $used   = $this->fuzorOptions !== [] || $this->filters !== [] || $this->boolean;
        if ($used && !$engine instanceof FuzorEngine) {
            throw new NotSupportedException('This search uses Fuzor features, but the Scout driver is not "fuzor".');
        }

        return $engine;
    }

    /**
     * Run a paginate() of Scout's, which maps the page onto models, with only what they need read
     * from the documents; unless a withRawResults() callback wants them whole.
     *
     * @template T
     * @param \Closure(): T $paginate
     * @return T
     */
    private function forModels(\Closure $paginate): mixed
    {
        $this->modelsOnly = $this->afterRawSearchCallback === null;
        try {
            return $paginate();
        } finally {
            $this->modelsOnly = false;
        }
    }

    private function fuzor(string $option, mixed $value): static
    {
        $this->fuzorOptions[$option] = $value;

        return $this;
    }
}
