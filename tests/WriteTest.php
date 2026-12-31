<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests;

use Fuzor\Scout\Tests\Models\Product;
use Illuminate\Support\Facades\DB;

/** When writes reach the index. */
final class WriteTest extends TestCase
{
    private static function total(string $query = ''): int
    {
        return Product::search($query)->raw()->totalHits;
    }

    public function testAWriteInATransactionWaitsForTheCommit(): void
    {
        DB::transaction(function (): void {
            self::product('Lamp');
            self::assertSame(0, self::total('lamp'));
        });

        self::assertSame(1, self::total('lamp'));
    }

    public function testARolledBackWriteNeverReachesTheIndex(): void
    {
        $lamp = self::product('Lamp');
        DB::beginTransaction();
        self::product('Chair');
        $lamp->delete();
        DB::rollBack();

        self::assertSame([1, 0], [self::total('lamp'), self::total('chair')]);
    }

    public function testNestedTransactionsWriteOnTheOuterCommit(): void
    {
        DB::transaction(function (): void {
            DB::transaction(static fn() => self::product('Lamp'));
            self::assertSame(0, self::total('lamp'));
        });

        self::assertSame(1, self::total('lamp'));
    }
}
