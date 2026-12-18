<?php

namespace EasyCo\Values;

/**
 * A postal code that was READ and found valid for its country (validation-architecture.md §3.1, «Postcode»): its normal form (`value()`: trimmed, upper-case) and the country it
 * was judged in. It is built ONLY by `App\Services\PostalCodes::parse($raw, $country)`, the one factory that holds the rule of each country; the constructor is private and the
 * single named builder is `@internal` to that class (an architecture test pins it).
 *
 * The normal forms live here and nowhere else: {@see self::normalise()} (what is stored and shown: trimmed, every run of spaces one space, upper-case) and {@see self::compact()}
 * (what is COMPARED: no whitespace at all; the shipping zones match on it, `EasyCo\Shipping\Matching\PostcodeNormalizer` calls it). No country is known to this class.
 */
final class PostalCode
{
    private function __construct(
        private readonly string $value,
        private readonly string $country,
    ) {
    }

    /** @internal Only `App\Services\PostalCodes::parse()` calls this, after the rule of the country has accepted the value. */
    public static function fromVerifiedParts(string $value, string $country): self
    {
        return new self($value, strtoupper($country));
    }

    /** Trimmed, every run of whitespace (a no-break space too) one space, upper-case. */
    public static function normalise(string $raw): string
    {
        return mb_strtoupper(trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $raw)));
    }

    /** No whitespace at all, upper-case: the form two postcodes are compared in («sw1a 1aa» and «SW1A1AA» are one). */
    public static function compact(string $raw): string
    {
        return mb_strtoupper((string) preg_replace('/[\s\p{Z}]+/u', '', $raw));
    }

    public function value(): string
    {
        return $this->value;
    }

    public function country(): string
    {
        return $this->country;
    }

    /** The comparison form of this code. */
    public function key(): string
    {
        return self::compact($this->value);
    }

    public function equals(self $other): bool
    {
        return $this->country === $other->country && $this->key() === $other->key();
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
