<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests;

use Fuzor\FacetOrder;
use Fuzor\Filter;
use Fuzor\Index;
use Fuzor\MatchingStrategy;
use Fuzor\Scout\Tests\Models\Host;
use Fuzor\Scout\Tests\Models\Note;
use Fuzor\Scout\Tests\Models\Product;
use Fuzor\Scout\Tests\Models\Status;
use Fuzor\SearchOptions;
use Fuzor\SearchResult;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Laravel\Scout\Builder as ScoutBuilder;
use Laravel\Scout\Exceptions\NotSupportedException;

final class SearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::shop();
    }

    /**
     * @param ScoutBuilder<Product> $search
     * @return list<string>
     */
    private static function titles(ScoutBuilder $search): array
    {
        return array_values($search->get()->map(static fn(Product $p): string => $p->title)->all());
    }

    public function testFindsWithATypoAndAPrefix(): void
    {
        self::assertSame(['Leather boots'], self::titles(Product::search('leathr')));
        self::assertSame(['Running shoes'], self::titles(Product::search('runn')));
        self::assertSame([], self::titles(Product::search('umbrella')));
    }

    public function testAnEmptyQueryBrowsesNewestFirst(): void
    {
        self::assertSame(
            ['Snow boots', 'Rubber boots', 'Running shoes', 'Leather boots'],
            self::titles(Product::search()),
        );
    }

    public function testWhereComparesLaravelValuesAsTheyWereIndexed(): void
    {
        $titles = static fn(string $field, mixed ...$rest): array
            => self::titles(Product::search()->where($field, ...$rest)->orderBy('price'));

        self::assertSame(['Rubber boots'], $titles('in_stock', false));
        self::assertSame(['Snow boots'], $titles('status', Status::Hidden));
        self::assertSame(['Rubber boots', 'Leather boots'], $titles('tags', 'sale'));
        self::assertSame(['Leather boots', 'Snow boots'], $titles('price', '>', 89));
        self::assertSame(['Running shoes', 'Leather boots', 'Snow boots'], $titles('price', '>=', '89'));
        self::assertSame(['Leather boots'], $titles('price', 129.5));
        self::assertSame(['Leather boots'], $titles('brand', '!=', 'Fellwalk'));
    }

    public function testDatesFilterAndSort(): void
    {
        Product::query()->each(static fn(Product $p) => $p->update(['published_at' => now()->subDays($p->id)]));

        self::assertSame(
            ['Leather boots', 'Running shoes'],
            self::titles(
                Product::search()->where('published_at', '>', now()->subDays(3)->addHour())->latest('published_at'),
            ),
        );
    }

    public function testRangesOnOneFieldAreCombined(): void
    {
        $search = Product::search()->where('price', '>', 25)->where('price', '<', 200)->orderByDesc('price');

        self::assertSame(['Leather boots', 'Running shoes'], self::titles($search));
        self::assertSame(
            ['Leather boots', 'Running shoes'],
            self::titles(Product::search()->whereBetween('price', 89, 129.5)->orderByDesc('price')),
        );
    }

    public function testWhereInAndNotIn(): void
    {
        self::assertSame(['Leather boots'], self::titles(Product::search()->whereIn('brand', ['Northpeak', 'Nobody'])));
        self::assertSame(['Leather boots'], self::titles(Product::search()->whereNotIn('brand', ['Fellwalk'])));
        self::assertSame([], self::titles(Product::search()->whereIn('brand', [])));
        self::assertCount(4, Product::search()->whereNotIn('brand', [])->get());
    }

    public function testAFilterTreeIsCombinedWithTheWheres(): void
    {
        $search = Product::search('boots')
            ->where('brand', 'Fellwalk')
            ->filter(Filter::any(['tags' => 'sale'], ['status' => 'hidden']))
            ->filter(['in_stock' => true]);

        self::assertSame(['Snow boots'], self::titles($search));
    }

    public function testFilteringOnNullIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Cannot filter 'brand' on null");
        Product::search()->where('brand', null)->get();
    }

    public function testPagination(): void
    {
        $page = Product::search('boots')->orderBy('price')->paginate(2, page: 2);

        self::assertSame(3, $page->total());
        self::assertSame(2, $page->lastPage());
        self::assertSame(['Snow boots'], array_map(static fn(Product $p): string => $p->title, $page->items()));
        self::assertTrue(Product::search('boots')->simplePaginate(2)->hasMorePages());
        self::assertFalse(Product::search('boots')->simplePaginate(2, page: 2)->hasMorePages());
    }

    public function testFacetsComeWithThePageAndIgnoreTheirOwnFilter(): void
    {
        $search = Product::search('boots')
            ->where('brand', 'Fellwalk')->where('price', '>', 20)->where('price', '<', 100)
            ->facets('brand', 'in_stock')->facetStats('price')->orderFacetsBy(FacetOrder::Count);
        $page   = $search->paginate(10);

        self::assertSame(1, $page->total());
        self::assertSame(['Fellwalk' => 1], $search->result()->facetDistribution['brand']);
        self::assertSame(['min' => 25.0, 'max' => 200.0], $search->result()->facetStats['price']);

        $search = Product::search()->where('brand', 'Northpeak')->facets('brand')->orderFacetsBy(FacetOrder::Count);
        self::assertSame(['Fellwalk' => 3, 'Northpeak' => 1], $search->result()->facetDistribution['brand']);
    }

    public function testFacetValueSearchTakesALimit(): void
    {
        self::assertCount(1, Product::search()->searchFacet('tags', limit: 1)->facetHits);
        self::assertCount(3, Product::search()->searchFacet('tags')->facetHits);
    }

    public function testFacetValueSearch(): void
    {
        $values = Product::search('boots')->where('in_stock', true)->searchFacet('brand', 'fell');

        self::assertSame([['value' => 'Fellwalk', 'count' => 1]], $values->facetHits);
    }

    public function testHighlightsAreSafeHtmlOnTheModel(): void
    {
        self::product('Boots <b>& more');

        $product = Product::search('boots more')->matching(MatchingStrategy::All)->highlight('title')->first();

        self::assertInstanceOf(Product::class, $product);
        self::assertSame(
            '<mark>Boots</mark> &lt;b&gt;&amp; <mark>more</mark>',
            $product->scoutFormatted('title'),
        );

        $product->save();
        $product->searchable();
        self::assertArrayNotHasKey('_formatted', Product::searchIndex()->get($product->id) ?? []);
    }

    public function testBooleanSearchAndDistinct(): void
    {
        self::assertSame(
            ['Leather boots', 'Running shoes'],
            self::titles(Product::search('leather or running')->boolean()->orderByDesc('price')),
        );
        self::assertSame(
            ['Rubber boots', 'Leather boots'],
            self::titles(Product::search()->distinct('brand')->orderBy('price')),
        );
    }

    public function testSynonymsOfTheDefinition(): void
    {
        self::product('Green sofa');

        self::assertSame(['Green sofa'], self::titles(Product::search('couch')));
    }

    public function testOptionsAndTheCallbackReachFuzor(): void
    {
        self::assertSame(1, Product::search('boot')->options(['limit' => 1])->raw()->hitsCount);
        self::assertSame(0, Product::search('le')->options(['asYouType' => false])->raw()->totalHits);

        $seen     = null;
        $callback = function (Index $index, string $query, SearchOptions $options) use (&$seen): SearchResult {
            $seen = $options->limit;

            return $index->search('running', $options);
        };
        $found = Product::search('boots', $callback)->take(3)->get();

        self::assertSame(3, $seen);
        self::assertSame(['Running shoes'], $found->pluck('title')->all());
    }

    public function testCursorAndKeysKeepTheOrder(): void
    {
        $search = Product::search('boots')->orderBy('price');

        self::assertSame([3, 1, 4], $search->keys()->all());
        self::assertSame([3, 1, 4], $search->cursor()->map(static fn(Product $p): int => $p->id)->all());
    }

    public function testTheQueryCallbackCountsInTheDatabase(): void
    {
        $cheap = static fn(EloquentBuilder $query) => $query->where('price', '<', 150);
        $page  = Product::search('boots')->query($cheap)->paginate(1);

        self::assertSame(2, $page->total());
    }

    public function testInfixMatchesInsideWordsButWholeWordsComeFirst(): void
    {
        foreach (['rebuilders.example', 'builderhub.example', 'bakery.example'] as $name) {
            Host::create(['name' => $name]);
        }
        $names = static fn(string $q): array => Host::search($q)->get()->pluck('name')->all();

        self::assertSame(['builderhub.example', 'rebuilders.example'], $names('build'));
        self::assertSame(['rebuilders.example'], $names('ebuil'));
        $all = Host::search('ilders.example')->matching(MatchingStrategy::All)->get();
        self::assertSame(['rebuilders.example'], $all->pluck('name')->all());
    }

    public function testTheInnerPartsOfWordsStayOutOfTheModels(): void
    {
        Host::create(['name' => 'rebuilders.example']);

        $host = Host::search('build')->highlight('*')->first();

        self::assertInstanceOf(Host::class, $host);
        // Fuzor's highlighter marks whole words and their starts, not a match inside a word.
        self::assertSame('rebuilders.example', $host->scoutFormatted('name'));
        self::assertNull($host->scoutFormatted('__infix'));
        self::assertArrayNotHasKey('__infix', $host->scoutMetadata());
        self::assertArrayHasKey('__infix', Host::search('build')->raw()->hits[0], 'raw() gives whole documents');
    }

    public function testUuidKeys(): void
    {
        $a = Host::create(['name' => 'alpha']);
        $b = Host::create(['name' => 'beta']);

        self::assertSame([$a->id, $b->id], Host::search()->orderBy('name')->keys()->all());
        self::assertSame([$b->id], Host::search()->where('id', $b->id)->get()->modelKeys());
        self::assertSame([$a->id], Host::search()->whereNotIn('id', [$b->id])->get()->modelKeys());
        $trimmed = Host::search('alpha')->options(['attributesToRetrieve' => ['name']])->get();
        self::assertSame([$a->id], $trimmed->modelKeys());

        $a->delete();
        self::assertSame(0, Host::search('alpha')->raw()->totalHits);
    }

    /** As Scout's database engine: newest first, which time-ordered UUIDs give by key. */
    public function testAnEmptyQueryListsStringKeysNewestFirst(): void
    {
        $names = ['first', 'second', 'third', 'fourth', 'fifth'];
        foreach ($names as $name) {
            Host::create(['name' => $name]);
            usleep(1500);
        }

        self::assertSame(array_reverse($names), Host::search()->get()->pluck('name')->all());
        $paged = [];
        foreach ([1, 2, 3] as $page) {
            foreach (Host::search()->paginate(2, page: $page)->items() as $host) {
                $paged[] = $host->name;
            }
        }
        self::assertSame(array_reverse($names), $paged);
    }

    public function testAnUnknownOptionIsNamed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown search option 'limt' in options()");
        Product::search('boots')->options(['limt' => 1])->get();
    }

    public function testACallbackMustReturnTheFuzorResult(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $callback = static fn(): array => [];
        Product::search('boots', $callback)->get(); // @phpstan-ignore argument.type (the wrong callback is the test)
    }

    public function testAModelWithScoutsOwnTrait(): void
    {
        Note::create(['text' => 'Buy milk']);

        self::assertSame(['Buy milk'], Note::search('milk')->get()->pluck('text')->all());
    }

    public function testFuzorFeaturesOnAnotherDriverAreRefused(): void
    {
        config(['scout.driver' => 'collection']);
        self::assertCount(3, Product::search('boots')->get());

        $this->expectException(NotSupportedException::class);
        Product::search('boots')->facets('brand')->get();
    }

    public function testAPageBeforeTheFirstIsTheFirst(): void
    {
        $first = Product::search('boots')->orderBy('price')->paginate(2, page: 1)->items();

        self::assertEquals($first, Product::search('boots')->orderBy('price')->paginate(2, page: 0)->items());
    }

    public function testFacetValuesInCountOrder(): void
    {
        $search = Product::search()->facets('tags')->orderFacetsBy(FacetOrder::Count);

        self::assertSame(['sale' => 2, 'new' => 1, 'winter' => 1], $search->result()->facetDistribution['tags']);
    }

    public function testRangesKeepTheTightestBound(): void
    {
        $search = Product::search()
            ->where('price', '>', 25)->where('price', '>', 10)
            ->where('price', '<', 200)->where('price', '<', 300)
            ->orderBy('price');

        self::assertSame(['Running shoes', 'Leather boots'], self::titles($search));
    }

    public function testAFilterMapOfSeveralFields(): void
    {
        $search = Product::search()->filter(['brand' => 'Fellwalk', 'in_stock' => false]);
        self::assertSame(['Rubber boots'], self::titles($search));
    }

    public function testWhereInTakesACollection(): void
    {
        self::assertSame(['Leather boots'], self::titles(Product::search()->whereIn('brand', collect(['Northpeak']))));
    }

    public function testWhereInRefusesOneValue(): void
    {
        $search = Product::search();
        $search->whereIns['brand'] = 'Northpeak';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("The values of whereIn('brand') must be a list.");
        $search->get();
    }

    public function testTheFormattedFieldsHoldNoFieldOfTheEngine(): void
    {
        Host::create(['name' => 'rebuilders.example']);

        $host = Host::search('build')->highlight('*')->first();

        self::assertInstanceOf(Host::class, $host);
        $formatted = $host->scoutMetadata()['_formatted'];
        self::assertIsArray($formatted);
        self::assertSame(['name'], array_keys(array_diff_key($formatted, ['id' => true])));
    }

    public function testAMalformedConditionIsRefused(): void
    {
        $search = Product::search();
        $search->orders[] = ['column' => 'price'];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An orderBy() needs a field name and a direction.');
        $search->get();
    }

    public function testAMalformedWhereIsRefused(): void
    {
        $search = Product::search();
        $search->wheres[] = ['field' => 'price'];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A where() needs a field name and an operator.');
        $search->get();
    }

    public function testTheOptionsAreListedWithAnUnknownOne(): void
    {
        $this->expectExceptionMessage('the options are those of Fuzor\\SearchOptions: asYouType, limit, offset, ');
        Product::search('boots')->options(['limt' => 1])->get();
    }
}
