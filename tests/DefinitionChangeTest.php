<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests;

use Fuzor\Scout\FuzorEngine;
use Fuzor\Scout\IndexDefinition;
use Fuzor\Scout\IndexManager;
use Fuzor\Scout\Tests\Models\Product;
use PHPUnit\Framework\Attributes\DataProvider;

/** What happens to an index when its model's definition changes with a deploy. */
final class DefinitionChangeTest extends TestCase
{
    /** @param array<string, mixed> $changes */
    private static function define(array $changes): void
    {
        Product::$definition = new \ReflectionClass(IndexDefinition::class)->newInstanceArgs([
            'searchable'   => ['title', 'body'],
            'filterable'   => ['brand', 'price', 'in_stock', 'status', 'tags', 'published_at'],
            'sortable'     => ['price', 'title', 'published_at'],
            'equivalences' => [['couch', 'sofa']],
            ...$changes,
        ]);
    }

    /** A deploy: the next request runs in a new process, with a new connection. */
    private static function deploy(): void
    {
        app(IndexManager::class)->close('products');
    }

    private static function engine(): FuzorEngine
    {
        return app(FuzorEngine::class);
    }

    public function testNewSynonymsApplyToTheNextSearchWithoutARebuild(): void
    {
        self::shop();
        self::assertSame(0, Product::search('wellies')->raw()->totalHits);

        self::define(['equivalences' => [['couch', 'sofa'], ['boots', 'wellies']]]);
        self::deploy();

        self::assertFalse(self::engine()->needsRebuild(new Product()));
        self::assertSame(3, Product::search('wellies')->raw()->totalHits);
        self::assertSame(3, Product::search('wellies')->raw()->totalHits, 'applied once, still there');

        self::define(['equivalences' => []]);
        self::deploy();
        self::assertSame(0, Product::search('wellies')->raw()->totalHits);
    }

    public function testSynonymsAreComparedOncePerConnection(): void
    {
        self::shop();
        Product::search('boots')->raw();
        $record = $this->directory . '/products.db.definition';
        self::assertFileExists($record);

        unlink($record);
        Product::search('boots')->raw();
        self::assertFileDoesNotExist($record, 'the open connection already compared them');

        self::deploy();
        Product::search('boots')->raw();
        self::assertFileExists($record);
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('documentChanges')]
    public function testAChangeOfTheDocumentsNeedsARebuild(array $changes): void
    {
        self::shop();
        self::define($changes);

        self::assertTrue(self::engine()->needsRebuild(new Product()));
        $this->command('fuzor:rebuild', ['model' => [Product::class], '--if-changed' => true])->assertSuccessful();
        self::assertFalse(self::engine()->needsRebuild(new Product()));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function documentChanges(): iterable
    {
        yield 'infix field added' => [['infix' => ['title']]];
        yield 'searchable field added' => [['searchable' => ['title', 'body', 'brand']]];
        yield 'filterable field added' => [['filterable' => ['brand', 'price']]];
        yield 'stop word added' => [['stopWords' => ['the']]];
    }

    public function testAChangedInfixLengthNeedsARebuild(): void
    {
        self::define(['infix' => ['title']]);
        self::shop();
        self::assertFalse(self::engine()->needsRebuild(new Product()));

        self::define(['infix' => ['title'], 'infixMinLength' => 2]);
        self::assertTrue(self::engine()->needsRebuild(new Product()));
    }

    /** Every field but the searchable ones: adding infix changes no schema, only the documents. */
    public function testInfixOnTheDefaultSearchableFieldsNeedsARebuild(): void
    {
        self::define(['searchable' => null]);
        self::shop();
        self::define(['searchable' => null, 'infix' => ['body']]);

        self::assertTrue(self::engine()->needsRebuild(new Product()));
    }

    public function testAnIndexWithoutARecordIsRebuiltOnce(): void
    {
        self::shop();
        unlink($this->directory . '/products.db.definition');
        self::deploy();

        self::assertTrue(self::engine()->needsRebuild(new Product()));
        self::assertSame(4, Product::search()->raw()->totalHits, 'searching goes on meanwhile');
        self::engine()->rebuild(new Product());
        self::assertFalse(self::engine()->needsRebuild(new Product()));
    }

    public function testDeletingAnIndexDeletesItsRecord(): void
    {
        self::shop();
        $this->command('scout:delete-index', ['name' => 'products'])->assertSuccessful();

        // The lock stays: another process may be waiting on it.
        self::assertSame([$this->directory . '/products.db.lock'], glob($this->directory . '/products.db*'));
        self::assertTrue(self::engine()->needsRebuild(new Product()));
    }

    /** @param array<string, mixed> $synonyms */
    #[DataProvider('multiWordSynonyms')]
    public function testSynonymsOfSeveralWordsAreRefused(array $synonyms): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a single word');
        new \ReflectionClass(IndexDefinition::class)->newInstanceArgs($synonyms);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function multiWordSynonyms(): iterable
    {
        yield 'in a group' => [['equivalences' => [['tv', 'television set']]]];
        yield 'a one-way source' => [['synonyms' => ['ice cream' => ['gelato']]]];
        yield 'a one-way target' => [['synonyms' => ['tee' => ['t-shirt']]]];
    }

    public function testTheRecordFollowsAppliedSynonyms(): void
    {
        self::shop();
        self::define(['equivalences' => [['boots', 'wellies']]]);
        self::deploy();
        Product::search('boots')->raw();

        $record = json_decode((string) file_get_contents($this->directory . '/products.db.definition'), true);
        self::assertIsArray($record);
        self::assertSame(new Product()->fuzorIndex()->synonymsFingerprint(), $record['synonyms']);
    }
}
