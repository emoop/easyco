<?php

namespace EasyCo\Values;

/**
 * A number of units somebody ASKED FOR (validation-architecture.md §3.1, «Quantity»): a whole number, at least 1, not above the maximum of the door that read it. It is built ONLY by
 * `App\Services\Quantities::parse($raw, $max)`, the one factory that reads what came in; the constructor is private and the single named builder is `@internal` to that class (an
 * architecture test pins it). It is not a stock level (0 is a stock level, it is not a quantity).
 */
final class Quantity
{
    private function __construct(private readonly int $value)
    {
    }

    /** @internal Only `App\Services\Quantities::parse()` calls this, after it has accepted the value. */
    public static function fromVerifiedParts(int $value): self
    {
        return new self($value);
    }

    public function value(): int
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return (string) $this->value;
    }
}
