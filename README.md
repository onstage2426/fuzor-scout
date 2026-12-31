# Fuzor for Laravel Scout

<p>
<a href="https://packagist.org/packages/onstage2426/fuzor-scout"><img alt="Packagist Version" src="https://img.shields.io/packagist/v/onstage2426/fuzor-scout"></a>
<a href="https://github.com/onstage2426/fuzor-scout/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/onstage2426/fuzor-scout/actions/workflows/ci.yml/badge.svg"></a>
<a href="LICENSE"><img alt="License: MIT" src="https://img.shields.io/badge/license-MIT-green"></a>
</p>

Search your Laravel models with typo tolerance, filters, facets and sorting, without running a search
server. This is a [Laravel Scout](https://laravel.com/docs/scout) engine for
[Fuzor](https://github.com/onstage2426/fuzor), which keeps each index in a single SQLite file.

```php
$search = Product::search('leathr boots')
    ->where('in_stock', true)
    ->facets('brand');

$products = $search->paginate(24);                         // finds "Leather boots"
$brands   = $search->result()->facetDistribution['brand']; // ['Fellwalk' => 1, 'Northpeak' => 1]
```

## Installation

Requires PHP 8.5+, Laravel 12 or 13, and SQLite 3.46+.

```bash
composer require onstage2426/fuzor-scout
```

```dotenv
SCOUT_DRIVER=fuzor
```

Indexes are stored in `storage/fuzor`. Set `FUZOR_PATH` to use another directory, on a local disk.

## Setting up a model

Add the `Searchable` trait and describe the index:

```php
use Fuzor\Scout\IndexDefinition;
use Fuzor\Scout\Searchable;

class Product extends Model
{
    use Searchable;

    protected $casts = ['price' => 'float', 'in_stock' => 'boolean'];

    public function toSearchableArray(): array
    {
        return $this->only(['name', 'description', 'sku', 'brand', 'price', 'in_stock', 'created_at']);
    }

    public function fuzorIndex(): IndexDefinition
    {
        return new IndexDefinition(
            searchable: ['name', 'description', 'sku'],
            filterable: ['brand', 'price', 'in_stock'],
            sortable: ['price', 'created_at'],
        );
    }
}
```

Then index the existing rows:

```bash
php artisan fuzor:rebuild Product
```

From here on, saving or deleting a model updates its index.

### Index options

All arguments of `IndexDefinition` are optional.

| Argument | Default | |
|---|---|---|
| `searchable` | `null` | Fields the query searches. `null`: every field that is not filterable or sortable |
| `filterable` | `[]` | Fields for `where()`, `filter()`, `facets()` and `distinct()` |
| `sortable` | `[]` | Fields for `orderBy()` |
| `infix` | `[]` | Searchable fields that also match inside a word: `mark` finds "landmark". For names and codes, not long text |
| `infixMinLength` | `3` | Shortest part of a word that `infix` matches |
| `stripHtml` | `false` | Index the text of HTML fields without the tags |
| `equivalences` | `[]` | Words that find each other: `[['sofa', 'couch']]` |
| `synonyms` | `[]` | One-way synonyms: `['laptop' => ['notebook']]` |
| `stopWords` | `[]` | Words to [leave out](https://onstage2426.github.io/fuzor/language#stop-words) |
| `stemmer` | `null` | Class of your [stemmer](https://onstage2426.github.io/fuzor/language#stemming) |
| `config` | `new Config()` | Typo tolerance, field boosts, limits and other [search settings](https://onstage2426.github.io/fuzor/reference#config) |

Dates are indexed as timestamps and enums by their value.

## Searching

Scout's own methods work as usual, and `where()` also takes `!=`, `<`, `<=`, `>` and `>=`. Fuzor adds:

| Method | |
|---|---|
| `whereBetween('price', 10, 50)` | Range, both ends included |
| `filter(['brand' => ['Northpeak', 'Fellwalk']])` | [Filter](https://onstage2426.github.io/fuzor/filtering-and-facets#filters) map, or a `Filter` tree for AND / OR / NOT |
| `facets('brand', 'in_stock')` | Count the values of these fields |
| `facetStats('price')` | Lowest and highest value |
| `orderFacetsBy(FacetOrder::Count)` | Most common values first, instead of alphabetical |
| `searchFacet('brand', 'no')` | Facet values starting with a text, with their counts |
| `distinct('brand', 2)` | At most two hits per brand |
| `highlight('name')` | Mark the matches |
| `crop('description', 120)` | Cut to an excerpt around the matches |
| `matching(MatchingStrategy::All)` | Require [every word](https://onstage2426.github.io/fuzor/searching#matching-strategy) |
| `asYouType(false)` | Match the last word whole, not as a prefix |
| `boolean()` | Read the query as an [expression](https://onstage2426.github.io/fuzor/searching#boolean-search): `leather (boots or shoes) -suede` |
| `options(['cropMarker' => '...'])` | Any other [search option](https://onstage2426.github.io/fuzor/reference#searchoptions) |

An empty query lists everything, newest first.

### Results

`result()` returns the Fuzor [result](https://onstage2426.github.io/fuzor/searching#the-result) behind the
models: totals, facet counts and stats.

Highlighted and cropped fields are on the model, as safe HTML:

```blade
{!! $product->scoutFormatted('name') !!}
```

A search reaches the first 1,000 matches. Raise that with
`config: new Config(limits: new Limits(totalHits: 5000))`.

`Product::searchIndex()` gives you the `Fuzor\Index` itself, for reading only.

## Deploying

After a change to `fuzorIndex()`, rebuild the index. Add this to your deploy script to rebuild only the
indexes that need it:

```bash
php artisan fuzor:rebuild --if-changed Product Order
```

Searches keep using the old index until the new one is ready, and models saved in the meantime end up in
the new one. Changes to synonyms and `config` need no rebuild.

| Option | |
|---|---|
| `--if-changed` | Skip indexes that are up to date |
| `--wait` | Wait for a rebuild that is already running, instead of failing |
| `--chunk=500` | Models to read from the database at a time |

`scout:import`, `scout:flush`, `scout:delete-index` and `scout:delete-all-indexes` work too.

## Learn more

The [Fuzor documentation](https://onstage2426.github.io/fuzor/) covers
[how a search ranks](https://onstage2426.github.io/fuzor/concepts#how-a-search-ranks),
[typo tolerance](https://onstage2426.github.io/fuzor/searching#typo-tolerance),
[facet counts](https://onstage2426.github.io/fuzor/filtering-and-facets#facet-counts) and
[performance](https://onstage2426.github.io/fuzor/performance).

## Contributing

Run `composer check` before opening a pull request.

## License

MIT, see [LICENSE](LICENSE).
