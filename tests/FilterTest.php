<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests;

use Fuzor\Exceptions\QueryException;
use Fuzor\Filter;
use Fuzor\Scout\Builder;
use Fuzor\Scout\IndexDefinition;
use Fuzor\Scout\Tests\Models\Note;
use Fuzor\Scout\Tests\Models\Product;
use Laravel\Scout\Builder as ScoutBuilder;
use PHPUnit\Framework\Attributes\DataProvider;

/** Filters as a Laravel application writes them: values from requests, fields by their model's name. */
final class FilterTest extends TestCase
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

    /** Request input is text: '129.50' is the number 129.5 to a decimal column. */
    public function testNumbersWrittenAsTextMatchTheirNumber(): void
    {
        self::assertSame(['Leather boots'], self::titles(Product::search()->where('price', '129.50')));
        self::assertSame(['Leather boots'], self::titles(Product::search()->where('price', '129.5')));
        self::assertSame(['Rubber boots'], self::titles(Product::search()->where('price', '25.00')));
        self::assertSame(['Rubber boots'], self::titles(Product::search()->where('price', '2.5e1')));
        self::assertSame(['Rubber boots'], self::titles(Product::search()->where('in_stock', '0')));
        self::assertSame(
            ['Rubber boots', 'Leather boots'],
            self::titles(Product::search()->whereIn('price', ['25.00', '129.50'])->orderBy('price')),
        );
        self::assertSame(
            ['Running shoes', 'Snow boots'],
            self::titles(Product::search()->whereNotIn('price', ['25.00', '129.50'])->orderBy('price')),
        );
        self::assertSame(
            ['Rubber boots', 'Running shoes', 'Snow boots'],
            self::titles(Product::search()->where('price', '!=', '129.50')->orderBy('price')),
        );
        self::assertSame(['Leather boots'], self::titles(Product::search()->filter(['price' => '129.50'])));
        self::assertSame(['Leather boots'], self::titles(Product::search()->filter(['price' => ['129.50']])));
        $options = Product::search()->options(['filter' => ['price' => '129.50']]);
        self::assertSame(['Leather boots'], self::titles($options));
    }

    /** Codes and versions in a text field are not numbers, however they look. */
    public function testTextThatLooksLikeANumberMatchesOnlyItsText(): void
    {
        foreach (['007', '7', '1.10', '1.1'] as $brand) {
            self::product("Brand {$brand}", ['brand' => $brand]);
        }
        $others = static fn(string $brand): array => array_values(array_diff(
            self::titles(Product::search()->orderBy('title')),
            ["Brand {$brand}"],
        ));

        foreach (['007', '7', '1.10', '1.1'] as $brand) {
            $one = ["Brand {$brand}"];
            self::assertSame($one, self::titles(Product::search()->where('brand', $brand)));
            self::assertSame($one, self::titles(Product::search()->whereIn('brand', [$brand])));
            self::assertSame($one, self::titles(Product::search()->filter(['brand' => $brand])));
            self::assertSame($one, self::titles(Product::search()->filter(['brand' => [$brand]])));
            $not = Product::search()->orderBy('title');
            self::assertSame($others($brand), self::titles((clone $not)->where('brand', '!=', $brand)));
            self::assertSame($others($brand), self::titles((clone $not)->whereNotIn('brand', [$brand])));
        }
    }

    /**
     * @param \Closure(Builder<Product>): mixed $search
     */
    #[DataProvider('undeclaredFields')]
    public function testAnUndeclaredFieldIsNamedWithTheDefinition(\Closure $search, string $message): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage($message);
        $search(Product::search());
    }

    /** @return iterable<string, array{\Closure(Builder<Product>): mixed, string}> */
    public static function undeclaredFields(): iterable
    {
        $filterable = "Product has no filterable field 'colour'. List it in the \$filterable fields of";
        yield 'where' => [static fn(Builder $s) => $s->where('colour', 'red')->get(), $filterable];
        yield 'range' => [static fn(Builder $s) => $s->where('colour', '>', 1)->get(), $filterable];
        yield 'whereIn' => [static fn(Builder $s) => $s->whereIn('colour', ['red'])->get(), $filterable];
        yield 'whereNotIn' => [static fn(Builder $s) => $s->whereNotIn('colour', ['red'])->get(), $filterable];
        yield 'filter map' => [static fn(Builder $s) => $s->filter(['colour' => 'red'])->get(), $filterable];
        yield 'facets' => [static fn(Builder $s) => $s->facets('colour')->get(), $filterable];
        yield 'facet stats' => [static fn(Builder $s) => $s->facetStats('colour')->get(), $filterable];
        yield 'distinct' => [static fn(Builder $s) => $s->distinct('colour')->get(), $filterable];
        yield 'facet search' => [static fn(Builder $s) => $s->searchFacet('colour'), $filterable];
        yield 'orderBy' => [
            static fn(Builder $s) => $s->orderBy('colour')->get(),
            "Product has no sortable field 'colour'. List it in the \$sortable fields of",
        ];
        yield 'the key, not declared' => [
            static fn(Builder $s) => $s->whereIn('id', [1])->get(),
            "Product has no filterable field 'id'.",
        ];
    }

    public function testAModelWithoutADefinitionIsToldHowToGetOne(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Use Fuzor\Scout\Searchable and list it in the $filterable fields');
        Note::search()->where('text', 'milk')->get();
    }

    public function testTheIntegerKeyFiltersAndSortsOnceDeclared(): void
    {
        Product::$definition = new IndexDefinition(searchable: ['title'], filterable: ['id'], sortable: ['id']);
        $this->command('fuzor:rebuild', ['model' => [Product::class]])->assertSuccessful();

        $first = Product::search()->whereIn('id', [1, 2])->orderBy('id');
        self::assertSame(['Leather boots', 'Running shoes'], self::titles($first));
        self::assertSame(['Running shoes'], self::titles(Product::search()->where('id', '2')));
    }

    public function testAFilterTreeIsLeftAsWritten(): void
    {
        self::assertSame(
            ['Leather boots', 'Rubber boots'],
            self::titles(
                Product::search()->filter(Filter::any(['price' => 129.5], ['price' => 25]))->orderByDesc('price'),
            ),
        );
    }

    public function testAFilterMapKeyThatIsANumberIsAFieldName(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("Product has no filterable field '2026'.");
        Product::search()->filter(['2026' => 'x'])->get(); // @phpstan-ignore argument.type (PHP makes the key an int)
    }
}
