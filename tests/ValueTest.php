<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests;

use Fuzor\Scout\Tests\Models\Status;
use Fuzor\Scout\Value;
use Illuminate\Support\Collection;
use Illuminate\Support\Stringable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValueTest extends TestCase
{
    public function testLaravelValuesBecomeWhatFuzorStores(): void
    {
        $date = new \DateTimeImmutable('2026-01-02 03:04:05 UTC');

        self::assertSame('hidden', Value::normalize(Status::Hidden));
        self::assertSame($date->getTimestamp(), Value::normalize($date));
        self::assertSame(['a', 'hidden'], Value::normalize(new Collection(['a', Status::Hidden])));
        self::assertSame('text', Value::normalize(new Stringable('text')));
        self::assertSame([[1, 'hidden']], Value::normalize([[1, Status::Hidden]]));
        self::assertTrue(Value::normalize(true), 'a searchable field keeps its boolean');
        self::assertSame([1, 0], Value::facet([true, false]), 'a filterable field stores no booleans');
    }

    /** @return iterable<string, array{mixed, string|int|float, string|int|float}> */
    public static function filterValues(): iterable
    {
        yield 'text' => ['red', 'red', 'red'];
        yield 'a number' => [129.5, 129.5, 129.5];
        yield 'a whole number' => ['25', '25', 25];
        yield 'trailing zeros' => ['129.50', '129.50', 129.5];
        yield 'leading zeros' => ['007', '007', 7];
        yield 'an exponent' => ['2.5e1', '2.5e1', 25.0];
        yield 'a large integer' => ['1234567890123456789', '1234567890123456789', 1234567890123456789];
        yield 'too large for a number' => ['1e999', '1e999', '1e999'];
        yield 'a boolean' => [false, 0, 0];
        yield 'an enum' => [Status::Active, 'active', 'active'];
    }

    #[DataProvider('filterValues')]
    public function testTextIsANumberOnlyInANumberField(
        mixed $value,
        string|int|float $asWritten,
        string|int|float $asNumber,
    ): void {
        self::assertSame($asWritten, Value::filter('f', $value));
        self::assertSame($asNumber, Value::filter('f', $value, true));
    }

    public function testAListConvertsEachValue(): void
    {
        self::assertSame(['a', '1.0'], Value::filterList('f', ['a', '1.0']));
        self::assertSame(['a', 1.0], Value::filterList('f', ['a', '1.0'], true));
    }

    public function testNoValueIsRefusedWithWhatToDoInstead(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Cannot filter 'f' on null: Fuzor filters on strings, numbers, booleans, enums and dates."
            . ' To filter on a missing value, index a field that says so.',
        );
        Value::filter('f', null);
    }

    public function testARangeNeedsANumber(): void
    {
        self::assertSame(25.0, Value::number('f', '25.00'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("The range on 'f' needs a number or a date, 'red' given.");
        Value::number('f', 'red');
    }
}
