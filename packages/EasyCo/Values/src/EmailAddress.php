<?php

namespace EasyCo\Values;

/**
 * THE ONE email address (validation-architecture.md §3.1): trimmed, lower-cased (multibyte-safe), at most 254 characters, checked by ONE validator
 * (PHP's FILTER_VALIDATE_EMAIL). Registration, login, the reset and resend paths, an email change, checkout, the recipient and invoice emails, the privacy
 * requests, the lock-outs, the order identity key and a staff member's email all build one of these and nothing else.
 *
 * Dots and `+tags` in the local part stay exactly as typed (deliberate: `a.b@gmail.com` and `ab@gmail.com` are two addresses to this shop; stripping
 * them would merge two different people). The key of an address is its normal form, so it is never cut: an address that is valid fits the key.
 *
 * Pure PHP, immutable, no framework. The constructor is private: `from()` throws `InvalidValue` (code `email.invalid` or `email.too_long`),
 * `tryFrom()` answers null.
 */
final class EmailAddress
{
    /** The longest address that is valid (RFC 5321 path limit); `accounts.email`, `orders.email` and the keys are wide enough for it. */
    public const MAX_LENGTH = 254;

    private function __construct(private readonly string $value)
    {
    }

    /** @throws InvalidValue */
    public static function from(string $raw): self
    {
        $normal = self::normalise($raw);

        if (strlen($normal) > self::MAX_LENGTH) {
            throw new InvalidValue('email.too_long');
        }

        if ($normal === '' || filter_var($normal, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidValue('email.invalid');
        }

        return new self($normal);
    }

    public static function tryFrom(?string $raw): ?self
    {
        if ($raw === null) {
            return null;
        }

        try {
            return self::from($raw);
        } catch (InvalidValue) {
            return null;
        }
    }

    /** The normal form of whatever was typed: trimmed and lower-cased. Not a validity check (a lookup of a mistyped address still needs one form to compare). */
    public static function normalise(string $raw): string
    {
        return mb_strtolower(trim($raw));
    }

    public function value(): string
    {
        return $this->value;
    }

    /** The identity key of an email (cod-protection-design.md §2): the normal form itself. */
    public function key(): string
    {
        return $this->value;
    }

    public function domain(): string
    {
        return substr($this->value, (int) strrpos($this->value, '@') + 1);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
