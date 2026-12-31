<?php

declare(strict_types=1);

namespace Fuzor\Scout;

use Illuminate\Contracts\Support\Arrayable;

/**
 * Turns PHP and Laravel values into the ones Fuzor stores, the same way in documents and in filters,
 * so where('published_at', '>', now()) compares with what was indexed.
 *
 * @internal
 */
final class Value
{
    /** Enums become their value, dates a Unix timestamp, collections arrays and stringables strings. */
    public static function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum        => $value->value,
            $value instanceof \UnitEnum          => $value->name,
            $value instanceof \DateTimeInterface => $value->getTimestamp(),
            $value instanceof Arrayable          => self::normalize($value->toArray()),
            $value instanceof \JsonSerializable  => self::normalize($value->jsonSerialize()),
            $value instanceof \Stringable        => (string) $value,
            is_array($value)                     => array_map(self::normalize(...), $value),
            default                              => $value,
        };
    }

    /** Fuzor stores no booleans in filterable and sortable fields: they become 1 and 0. */
    public static function facet(mixed $value): mixed
    {
        $value = self::normalize($value);

        return match (true) {
            is_bool($value)  => (int) $value,
            is_array($value) => array_map(self::facet(...), $value),
            default          => $value,
        };
    }

    /**
     * The value a filter on $value matches. Fuzor compares text as written: '007' is not '7', nor
     * '1.10' '1.1'. In a field that holds numbers ($isNumber) text is read as its number, so that
     * '129.50', as request input or a decimal column has it, matches 129.5.
     */
    public static function filter(string $field, mixed $value, bool $isNumber = false): string|int|float
    {
        $value = self::facet($value);
        if ($isNumber && is_string($value) && is_numeric($value)) {
            $number = 0 + $value;

            return is_finite((float) $number) ? $number : $value;
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        throw new \InvalidArgumentException(sprintf(
            "Cannot filter '%s' on %s: Fuzor filters on strings, numbers, booleans, enums and dates."
            . ' To filter on a missing value, index a field that says so.',
            $field,
            get_debug_type($value),
        ));
    }

    /**
     * filter() of each value.
     *
     * @param iterable<mixed> $values
     * @return list<string|int|float>
     */
    public static function filterList(string $field, iterable $values, bool $isNumber = false): array
    {
        $list = [];
        foreach ($values as $value) {
            $list[] = self::filter($field, $value, $isNumber);
        }

        return $list;
    }

    /** One bound of a range. */
    public static function number(string $field, mixed $value): float
    {
        $value = self::filter($field, $value);
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException("The range on '{$field}' needs a number or a date, '{$value}' given.");
        }

        return (float) $value;
    }
}
