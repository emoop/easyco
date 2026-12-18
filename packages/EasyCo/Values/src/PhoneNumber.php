<?php

namespace EasyCo\Values;

/**
 * A phone number that was READ and found valid (validation-architecture.md §3.1): its E.164 form (`+359888123456`), the region it belongs to, the
 * libphonenumber type name and whether it is a fixed line. It carries its normal form (`e164()`) and its identity key (`key()`: the E.164 form) and nothing
 * that can change.
 *
 * It is built ONLY by `App\Services\PhoneNumbers::parse($raw, $country)`, the one reader that holds the library and the country rules: the constructor is
 * private and the single named builder is `@internal` to that class (an architecture test pins it). A national number needs a country; a number written with
 * `+` or `00` belongs to any. This class has no regex of its own for a phone and no knowledge of any country.
 *
 * The courier's own rule (BOX NOW's `^\+[1-9]\d{7,14}$`) stays the courier's: it is applied to `e164()`.
 */
final class PhoneNumber
{
    /**
     * The four public properties are what `App\Services\PhoneParse` (listed in module-api.md, "the rules of the core an assembler must not repeat") always had; `PhoneParse` is now an
     * alias of this class, so a module that reads `->e164`, `->region`, `->type` or `->isFixedLine` keeps working. Core code uses the methods.
     */
    private function __construct(
        public readonly string $e164,
        public readonly string $region,
        public readonly string $type,
        public readonly bool $isFixedLine,
    ) {
    }

    /** @internal Only `App\Services\PhoneNumbers::parse()` calls this, after libphonenumber has found the number valid. */
    public static function fromVerifiedParts(string $e164, string $region, string $type, bool $fixedLine): self
    {
        if (! PhoneKey::isE164($e164)) {
            throw new InvalidValue('phone.invalid');
        }

        return new self($e164, $region, $type, $fixedLine);
    }

    public function e164(): string
    {
        return $this->e164;
    }

    public function region(): string
    {
        return $this->region;
    }

    /** The libphonenumber type name (`MOBILE`, `FIXED_LINE`, `FIXED_LINE_OR_MOBILE` …). */
    public function type(): string
    {
        return $this->type;
    }

    public function isFixedLine(): bool
    {
        return $this->isFixedLine;
    }

    public function key(): string
    {
        return PhoneKey::forE164($this->e164);
    }

    public function equals(self $other): bool
    {
        return $this->e164 === $other->e164;
    }

    public function __toString(): string
    {
        return $this->e164;
    }
}
