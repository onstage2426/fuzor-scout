<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests;

use Fuzor\Scout\Tests\Models\Host;
use Fuzor\Scout\Tests\Models\Product;
use Fuzor\SearchResult;
use Illuminate\Support\Facades\DB;

/** What a search reads from the documents: models need their keys, raw() gets everything. */
final class RetrievalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::shop();
    }

    public function testModelsReadOnlyTheirKeys(): void
    {
        $search = Product::search('boots');
        $search->get();
        self::assertSame(['id'], array_keys($search->result()->hits[0]));

        $search = Product::search('boots');
        $search->paginate(2);
        self::assertSame(['id'], array_keys($search->result()->hits[0]));

        $search = Product::search('boots');
        $search->simplePaginate(2);
        self::assertSame(['id'], array_keys($search->result()->hits[0]));

        $search = Product::search('boots');
        $search->cursor()->all();
        self::assertSame(['id'], array_keys($search->result()->hits[0]));
    }

    public function testRawGetsWholeDocuments(): void
    {
        self::assertSame('Leather boots', Product::search('leather')->raw()->hits[0]['title']);
        $search = Product::search('leather');
        $search->paginateRaw(2);
        self::assertSame('Leather boots', $search->result()->hits[0]['title']);
    }

    public function testAWithRawResultsCallbackGetsWholeDocuments(): void
    {
        $seen   = null;
        $models = Product::search('leather')
            ->withRawResults(static function (SearchResult $result) use (&$seen): void {
                $seen = $result->hits[0]['title'] ?? null;
            })
            ->get();

        self::assertSame('Leather boots', $seen);
        self::assertCount(1, $models);
    }

    public function testHighlightedFieldsAreRead(): void
    {
        $product = Product::search('leather')->highlight('title')->crop('body')->first();

        self::assertInstanceOf(Product::class, $product);
        self::assertSame('<mark>Leather</mark> boots', $product->scoutFormatted('title'));
    }

    public function testAskedForFieldsAreKept(): void
    {
        $search = Product::search('leather')->options(['attributesToRetrieve' => ['brand', 'price']]);
        $search->get();

        self::assertSame(['brand' => 'Northpeak', 'price' => 129.5, 'id' => 1], $search->result()->hits[0]);
    }

    public function testAStringKeyIsAlwaysRead(): void
    {
        $host = Host::create(['name' => 'alpha']);

        $search = Host::search('alpha');
        self::assertSame([$host->id], $search->get()->modelKeys());
        self::assertSame(['id', '__scout_key'], array_keys($search->result()->hits[0]));
    }

    public function testKeysReadOnlyTheKeys(): void
    {
        $search = Product::search('boots');
        $search->keys();

        self::assertSame(['id'], array_keys($search->result()->hits[0]));
    }

    public function testTheSameBuilderReadsWholeDocumentsAfterAPage(): void
    {
        $search = Product::search('leather');
        $search->paginate(2);
        $search->paginateRaw(2);

        self::assertSame('Leather boots', $search->result()->hits[0]['title']);
    }

    public function testAskedForFieldsOfAStringKeyModelKeepTheKey(): void
    {
        Host::create(['name' => 'alpha']);
        $search = Host::search('alpha')->options(['attributesToRetrieve' => ['name']]);
        $search->get();

        self::assertSame(['name', 'id', '__scout_key'], array_keys($search->result()->hits[0]));
    }

    public function testNoHitsAskTheDatabaseNothing(): void
    {
        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });

        self::assertCount(0, Product::search('umbrella')->get());
        self::assertCount(0, Product::search('umbrella')->cursor());
        self::assertSame(0, $queries);
    }

    public function testCroppedFieldsAreSafeHtml(): void
    {
        self::product('Boots <b>& more', ['body' => 'Warm <i>boots</i> & socks']);

        $product = Product::search('socks')->crop('body')->first();

        self::assertInstanceOf(Product::class, $product);
        self::assertSame('Warm &lt;i&gt;boots&lt;/i&gt; &amp; socks', $product->scoutFormatted('body'));
        self::assertNull($product->scoutFormatted('title'), 'only the fields asked for');
    }

    public function testACropLengthReachesFuzor(): void
    {
        self::product('Long', ['body' => str_repeat('filler ', 40) . 'needle' . str_repeat(' filler', 40)]);

        $product = Product::search('needle')->crop('body', 20)->first();

        self::assertInstanceOf(Product::class, $product);
        self::assertLessThan(40, mb_strlen((string) $product->scoutFormatted('body')));
    }
}
