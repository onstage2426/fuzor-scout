<?php

declare(strict_types=1);

namespace Fuzor\Scout\Tests;

use Fuzor\Scout\Infix;
use Fuzor\Tokenizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Infix copies how Fuzor splits words, which Fuzor does not expose: these keep the two the same. */
final class InfixTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function texts(): iterable
    {
        yield 'ascii with punctuation' => ['Rebuilders, Inc. sells 4x4 trucks; e-mail sales@rebuilders.example!'];
        yield 'connector' => ['snake_case and_more'];
        yield 'accents' => ['Crème brûlée à la façon de Zoë'];
        yield 'combining marks' => ["Cafe\u{0301} and \u{0301}alone"];
        yield 'greek' => ['Ελληνικά κείμενα με τόνους'];
        yield 'hindi' => ['हिन्दी पाठ'];
        yield 'turkish' => ['İstanbul ışık'];
        yield 'digits' => ['2026-12-30 v2.0.1 ١٢٣'];
        yield 'cjk and kana' => ['東京タワー and 서울'];
        yield 'thai' => ['ภาษาไทย test'];
    }

    #[DataProvider('texts')]
    public function testWordsAreSplitAsFuzorSplitsThem(string $text): void
    {
        self::assertSame(Tokenizer::split($text), Infix::words($text));
    }

    #[DataProvider('texts')]
    public function testWordsFuzorSplitsIntoNgramsGetNoEndings(string $text): void
    {
        $ngrams = array_diff(Tokenizer::tokenize($text), Tokenizer::split($text));
        foreach (Infix::words($text) as $word) {
            $endings = Infix::endings($word, 1);
            $isNgram = array_any($ngrams, static fn(string $gram): bool => str_contains($word, $gram));
            self::assertSame($isNgram, $endings === [] && mb_strlen($word) > 1, $word);
        }
    }

    public function testEndingsAreTheInnerPartsFromTheMinimumLength(): void
    {
        self::assertSame(['ark', 'rk'], Infix::endings('Mark', 2));
        self::assertSame(['ark'], Infix::endings(['Mark', ['mark']], 3));
        self::assertSame([], Infix::endings('ark', 3));
        self::assertSame(['23', '3'], Infix::endings(123, 1));
        self::assertSame([], Infix::endings(null, 1));
    }

    public function testAnEndingNeverStartsWithACombiningMark(): void
    {
        self::assertSame(["afe\u{0301}", "fe\u{0301}", "e\u{0301}"], Infix::endings("cafe\u{0301}", 1));
    }

    public function testALongWordGetsABoundedNumberOfEndings(): void
    {
        $endings = Infix::endings(str_repeat('a', 50) . str_repeat('b', 50), 1);

        self::assertCount(64, $endings);
        self::assertSame(str_repeat('a', 49) . str_repeat('b', 50), $endings[0]);
    }

    public function testAWordAfterAnNgramWordGetsItsEndings(): void
    {
        self::assertSame(['ark'], Infix::endings('タワー mark', 3));
    }
}
