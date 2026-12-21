<?php

namespace EasyCo\Pricing;

use InvalidArgumentException;

/**
 * A percent as a whole number of basis points: 1 % = 100 bp, 0 .. 10000 (0 % .. 100 %). THE one percent of the shop (validation-architecture.md §3.1, «Percent»): a campaign, a price list and a promo code hold
 * one, the badge and the admin texts print one, and the maths on money goes through Rounding with one. Pure PHP, immutable, integers only — no float ever touches a percent.
 *
 * The CEILINGS are not decided here: a promo code may be up to 100 % (a gift code); a price list stays under 100 % (PriceListWriter refuses 100). This class only knows what a percent can be.
 */
final class BasisPoints
{
    public const MAX = 10000;

    private function __construct(private readonly int $value)
    {
    }

    /** @throws InvalidArgumentException outside 0 .. 10000 */
    public static function of(int $value): self
    {
        if ($value < 0 || $value > self::MAX) {
            throw new InvalidArgumentException("Basis points must be between 0 and 10000, got {$value}.");
        }

        return new self($value);
    }

    /**
     * What a person types: 12.5 / 12,5 / 12.50 => 1250, by string arithmetic (no float), at most two decimals, 0.01 to 100. Anything else — a sign, letters, 0, 100.01, three decimals — is null.
     */
    public static function parse(?string $text): ?self
    {
        $text = str_replace(',', '.', trim((string) $text));

        if (! preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $text, $match)) {
            return null;
        }

        $value = ((int) $match[1]) * 100 + (int) str_pad($match[2] ?? '', 2, '0');

        return $value >= 1 && $value <= self::MAX ? new self($value) : null;
    }

    public function value(): int
    {
        return $this->value;
    }

    /** The percent as the text a merchant types: 1250 => "12.5", 1000 => "10", 9999 => "99.99". */
    public function text(): string
    {
        $whole = intdiv($this->value, 100);
        $fraction = $this->value % 100;

        if ($fraction === 0) {
            return (string) $whole;
        }

        return $whole.'.'.rtrim(str_pad((string) $fraction, 2, '0', STR_PAD_LEFT), '0');
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
