<?php

declare(strict_types=1);

namespace Fuzor\Scout;

/**
 * Substring matching on a word index: every ending of a word is indexed as a word of its own, and
 * Fuzor matches the last query word as a prefix, so any inner part is the prefix of some ending.
 *
 * @internal
 */
final class Infix
{
    /** How Fuzor\Tokenizer splits words, which it does not expose; InfixTest compares the two. */
    private const string WORD = '/[\p{L}\p{N}\p{Pc}@][\p{L}\p{N}\p{Pc}\p{M}@]*/u';

    /** Scripts Fuzor splits into n-grams, which match inside words already; InfixTest compares them. */
    private const string NGRAM_SCRIPT = '/[\x{4E00}-\x{9FFF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}\x{0E00}-\x{0E7F}]/u';

    /** Endings per word: bounds what a long token (a hash, a base64 string) adds. */
    private const int MAX_ENDINGS = 64;

    /**
     * The words of $text, lowercased, as Fuzor splits them.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        preg_match_all(self::WORD, mb_strtolower($text, 'UTF-8'), $matches);

        return $matches[0];
    }

    /**
     * The endings of every word in $value, shorter than the word itself.
     *
     * @return list<string>
     */
    public static function endings(mixed $value, int $minLength): array
    {
        $endings = [];
        foreach (self::strings($value) as $text) {
            foreach (self::words($text) as $word) {
                if (preg_match(self::NGRAM_SCRIPT, $word) === 1) {
                    continue;
                }
                $characters = mb_str_split($word, 1, 'UTF-8');
                $last       = min(count($characters) - $minLength, self::MAX_ENDINGS);
                for ($i = 1; $i <= $last; $i++) {
                    if (preg_match('/^\p{M}/u', $characters[$i]) !== 1) {
                        $endings[implode('', array_slice($characters, $i))] = true;
                    }
                }
            }
        }

        return array_map(strval(...), array_keys($endings));
    }

    /** @return iterable<string> */
    private static function strings(mixed $value): iterable
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                yield from self::strings($item);
            }
        } elseif (is_string($value) || is_int($value) || is_float($value)) {
            yield (string) $value;
        }
    }
}
