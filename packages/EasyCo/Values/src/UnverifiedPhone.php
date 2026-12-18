<?php

namespace EasyCo\Values;

/**
 * A legacy phone value that could NOT be read as a number (an old row, text the library refuses): it keeps the old «last nine digits» key, but with its own
 * type marker (`u:`), so it can never be mistaken for, or silently matched against, a `PhoneNumber`. Fewer than nine digits is no value at all (an odd or short
 * number never matches and is never blocked). It is never stored as a phone: it exists only to key and find what is already there.
 */
final class UnverifiedPhone
{
    private function __construct(private readonly string $digits)
    {
    }

    public static function tryFrom(?string $raw): ?self
    {
        $digits = preg_replace('/[^0-9]+/', '', (string) $raw);

        if ($digits === null || strlen($digits) < PhoneKey::UNVERIFIED_DIGITS) {
            return null;
        }

        return new self($digits);
    }

    public function key(): string
    {
        return PhoneKey::forUnverifiedDigits($this->digits);
    }
}
