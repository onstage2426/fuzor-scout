<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests;

use Fuzor\Exceptions\QueryException;
use Fuzor\Index;
use Fuzor\Scout\FuzorEngine;
use Fuzor\Scout\IndexDefinition;
use Fuzor\Scout\IndexManager;
use Fuzor\Scout\OutdatedIndex;
use Fuzor\Scout\RebuildInProgress;
use Fuzor\Scout\Tests\Models\Host;
use Fuzor\Scout\Tests\Models\Product;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

final class IndexingTest extends TestCase
{
    private static function total(string $query = ''): int
    {
        return Product::search($query)->raw()->totalHits;
    }

    public function testModelsAreIndexedUpdatedAndDeleted(): void
    {
        $product = self::product('Lamp');
        self::assertSame(1, self::total('lamp'));

        $product->update(['title' => 'Chair']);
        self::assertSame([0, 1], [self::total('lamp'), self::total('chair')]);

        $product->update(['title' => 'Draft']);
        self::assertSame(0, self::total());

        $product->update(['title' => 'Chair']);
        $product->delete();
        self::assertSame(0, self::total('chair'));
    }

    public function testSoftDeletedModelsWhenScoutKeepsThem(): void
    {
        config(['scout.soft_delete' => true]);
        $this->refreshObserver();
        self::product('Kept lamp');
        self::product('Trashed lamp')->delete();

        self::assertSame(['Kept lamp'], Product::search('lamp')->get()->pluck('title')->all());
        self::assertSame(['Trashed lamp'], Product::search('lamp')->onlyTrashed()->get()->pluck('title')->all());
        self::assertCount(2, Product::search('lamp')->withTrashed()->get());

        $this->command('fuzor:rebuild', ['model' => [Product::class]])->assertSuccessful();
        self::assertCount(2, Product::search('lamp')->withTrashed()->get());
    }

    /** Scout reads the setting when the model boots. */
    private function refreshObserver(): void
    {
        Product::flushEventListeners();
        Product::clearBootedModels();
        $this->app?->forgetInstance(FuzorEngine::class);
    }

    public function testQueuedWritesAndRemovals(): void
    {
        config(['scout.queue' => true, 'queue.default' => 'sync']);
        $product = self::product('Lamp');
        $host    = Host::create(['name' => 'alpha']);
        self::assertSame([1, 1], [self::total(), Host::search()->raw()->totalHits]);

        $product->delete();
        $host->delete();
        self::assertSame([0, 0], [self::total(), Host::search()->raw()->totalHits]);
    }

    public function testScoutsOwnCommands(): void
    {
        Product::withoutSyncingToSearch(static fn() => self::shop());
        self::assertSame(0, self::total());

        $this->command('scout:import', ['model' => Product::class])->assertSuccessful();
        self::assertSame(4, self::total());
        $this->command('scout:flush', ['model' => Product::class])->assertSuccessful();
        self::assertSame(0, self::total());

        $this->command('scout:delete-index', ['name' => Product::class])->assertSuccessful();
        self::assertFalse(app(IndexManager::class)->exists('products'));
        self::assertSame(0, self::total());
        $this->command('scout:delete-all-indexes')->assertSuccessful();
        self::assertSame([], app(IndexManager::class)->names());
    }

    public function testRebuildReadsTheDatabase(): void
    {
        self::product('Old');
        Product::withoutSyncingToSearch(static function (): void {
            Product::query()->toBase()->update(['title' => 'New']);
            self::product('Draft');
        });

        $this->command('fuzor:rebuild', ['model' => [Product::class], '--chunk' => 1])->assertSuccessful();

        self::assertSame([0, 1, 1], [self::total('old'), self::total('new'), self::total()]);
    }

    public function testWritesDuringARebuildAreKept(): void
    {
        self::shop();
        $engine = app(FuzorEngine::class);
        $done   = false;

        $count = $engine->rebuild(new Product(), function () use (&$done): void {
            if ($done) {
                return;
            }
            $done = true;
            // The first two are read by now: these would all be lost with the old file.
            Product::findOrFail(1)->update(['title' => 'Renamed boots']);
            Product::findOrFail(2)->delete();
            self::product('Added boots');
            self::assertSame(1, self::total('renamed'));
        }, chunk: 2);

        self::assertSame(4, $count);
        self::assertSame([1, 0, 1], [self::total('renamed'), self::total('running'), self::total('added')]);
        self::assertSame([], glob($this->directory . '/*.journal'));
    }

    public function testAFailedRebuildLeavesTheIndex(): void
    {
        self::shop();
        try {
            app(FuzorEngine::class)->rebuild(new Product(), static fn() => throw new \DomainException('stop'));
            self::fail();
        } catch (\DomainException) {
        }

        self::assertSame(4, self::total());
        self::assertFalse(app(IndexManager::class)->isRebuilding('products'));
        self::product('After');
        self::assertSame(1, self::total('after'));
    }

    public function testOnlyOneRebuildAtATime(): void
    {
        self::shop();
        $engine = app(FuzorEngine::class);

        $this->expectException(RebuildInProgress::class);
        $engine->rebuild(new Product(), static function () use ($engine): void {
            $engine->rebuild(new Product());
        });
    }

    /** Several processes write while another rebuilds: nothing may be missing afterwards. */
    public function testConcurrentProcesses(): void
    {
        $source = $this->directory . '/source';
        mkdir($source, recursive: true);
        $writers = [];
        for ($worker = 0; $worker < 4; $worker++) {
            $writers[] = $writer = new Process([
                PHP_BINARY,
                __DIR__ . '/Support/writer.php',
                $this->directory,
                (string) $worker,
            ]);
            $writer->start();
        }

        $definition = new IndexDefinition(searchable: ['t']);
        $manager    = new IndexManager($this->directory);
        $documents  = static fn(array $ids): array => array_values(array_map(
            static fn(string $id): array => ['id' => (int) $id, 't' => "word{$id}"],
            array_filter($ids, is_string(...)),
        ));
        $rebuilds = 0;
        while (array_any($writers, static fn(Process $writer): bool => $writer->isRunning())) {
            $manager->rebuild(
                'c',
                $definition,
                $definition->schema(),
                static function (Index $new) use ($documents, $source): void {
                    $new->insert($documents(array_diff(scandir($source) ?: [], ['.', '..'])));
                    usleep(20_000);
                },
                static fn(Index $new, array $keys) => $new->upsert($documents($keys)),
                wait: true,
            );
            $rebuilds++;
        }

        foreach ($writers as $writer) {
            self::assertSame(0, $writer->getExitCode(), $writer->getErrorOutput() . $writer->getOutput());
        }
        self::assertGreaterThan(3, $rebuilds);
        self::assertCount(240, $manager->open('c', $definition, $definition->schema()));
    }

    public function testAnIndexThatIsBeingCreatedIsNotSeenHalfMade(): void
    {
        for ($round = 0; $round < 3; $round++) {
            $openers = [];
            $start   = microtime(true) + 0.3;
            for ($i = 0; $i < 8; $i++) {
                $openers[] = $this->opener("round{$round}", $start);
            }
            foreach ($openers as $opener) {
                $opener->wait();
                self::assertSame(0, $opener->getExitCode(), $opener->getErrorOutput() . $opener->getOutput());
            }
        }
    }

    /** A rebuild holds the lock while it catches up with writes; searches must not wait for that. */
    public function testOpeningAnIndexDoesNotWaitForARebuild(): void
    {
        $this->opener('c', 0)->wait();
        $lock = fopen($this->directory . '/c.db.lock', 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        $opener = $this->opener('c', 0);
        $opener->setTimeout(10);
        self::assertSame(0, $opener->wait(), $opener->getErrorOutput() . $opener->getOutput());
        fclose($lock);
    }

    private function opener(string $name, float $start): Process
    {
        $opener = new Process([
            PHP_BINARY,
            __DIR__ . '/Support/opener.php',
            $this->directory,
            $name,
            sprintf('%.6F', $start),
        ]);
        $opener->start();

        return $opener;
    }

    public function testAChangedDefinitionKeepsWorkingUntilTheRebuild(): void
    {
        self::shop();
        $engine = app(FuzorEngine::class);
        self::assertFalse($engine->needsRebuild(new Product()));

        Product::$definition = new IndexDefinition(searchable: ['title'], filterable: ['title'], sortable: ['price']);
        self::assertTrue($engine->needsRebuild(new Product()));
        self::assertSame(3, self::total('boots'));
        self::product('More boots');
        self::assertSame(4, self::total('boots'));

        try {
            Product::search()->where('title', 'Snow boots')->raw();
            self::fail();
        } catch (OutdatedIndex $e) {
            self::assertStringContainsString('fuzor:rebuild "' . Product::class . '"', $e->getMessage());
        }

        $this->command('fuzor:rebuild', ['model' => [Product::class], '--if-changed' => true])->assertSuccessful();
        self::assertFalse($engine->needsRebuild(new Product()));
        self::assertSame(1, Product::search()->where('title', 'Snow boots')->raw()->totalHits);
    }

    public function testAMistakenFieldIsNotBlamedOnTheIndex(): void
    {
        self::shop();

        $this->expectException(QueryException::class);
        Product::search()->where('colour', 'red')->raw();
    }

    public function testRebuildRefusesWhatIsNotSearchable(): void
    {
        $this->command('fuzor:rebuild', ['model' => ['Nothing']])->assertFailed();
    }

    public function testRebuildRefusesABadChunk(): void
    {
        $this->command('fuzor:rebuild', ['model' => [Product::class], '--chunk' => 'many'])->assertFailed();
        $this->command('fuzor:rebuild', ['model' => [Product::class], '--chunk' => '0'])->assertFailed();
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('invalidDefinitions')]
    public function testInvalidDefinitions(array $arguments): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new \ReflectionClass(IndexDefinition::class)->newInstanceArgs($arguments);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidDefinitions(): iterable
    {
        yield 'infix field not listed as searchable' => [['searchable' => ['a'], 'infix' => ['b']]];
        yield 'infix field filterable only' => [['filterable' => ['b'], 'infix' => ['b']]];
        yield 'infix length' => [['infixMinLength' => 0]];
    }

    public function testIndexNamesAreSafeFileNames(): void
    {
        $manager = new IndexManager('/data');

        self::assertSame('/data/a%2F..%2Fb.db', $manager->path('a/../b'));
    }
}
