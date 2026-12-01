<?php

namespace EasyCo\Shipping\Carrier;

use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;

/**
 * One setting a courier needs from the merchant (courier-integration-design.md §5), declared by its package so the
 * «Куриери» page renders whatever it declares and core lists nothing.
 *
 * `perEnvironment`: stored under separate test / production keys, so switching the environment never sends one
 * environment's credentials to the other (§10.1). A SECRET is write-only and encrypted; a HOST is a bare domain name
 * that must be on the declared suffix allowlist (it feeds the outbound allowlist, so it is checked on save AND on read).
 */
final class CourierField
{
    public const TEXT = 'text';

    public const SECRET = 'secret';

    public const HOST = 'host';

    /** A plain e-mail address (the sender profile). */
    public const EMAIL = 'email';

    /** A phone number the application reads with its one phone parser (the sender profile); stored as E.164. */
    public const PHONE = 'phone';

    /** The access data of the courier (host, credentials): shown in the environment sections. */
    public const SECTION_ACCESS = 'access';

    /** The sender and the warehouse (COUR-3a.5): shown in the card's own «Подател и склад» section; none of it is a secret. */
    public const SECTION_SENDER = 'sender';

    /**
     * @param  string  $name  [a-z0-9_]
     * @param  string  $label  a lang key under `couriers.` (e.g. `boxnow.client_id`)
     * @param  list<string>  $hostSuffixes  HOST only: registrable domains the value must equal or sit under
     * @param  array<string, string>  $defaults  environment value (`test` / `production`) => the value used while nothing is stored;
     *                                           still checked like a stored one (a HOST default must be on the allowlist)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $kind = self::TEXT,
        public readonly bool $perEnvironment = true,
        public readonly int $max = 120,
        public readonly array $hostSuffixes = [],
        public readonly array $defaults = [],
        /** False for a field the courier works without (BOX NOW's partner id): it never makes the page say «Липсват данни». */
        public readonly bool $required = true,
        /** Where the settings page shows it: SECTION_ACCESS (the environment sections) or SECTION_SENDER. */
        public readonly string $section = self::SECTION_ACCESS,
        /** A TEXT field only: the regex the whole (trimmed) value must match, checked on save and again on every read (like a CourierOption's pattern). */
        public readonly ?string $pattern = null,
    ) {
        if ($pattern !== null && ($kind !== self::TEXT || @preg_match($pattern, '') === false)) {
            throw InvalidCarrierDataException::field(self::class, 'pattern', 'only a text field has a pattern, and it must be a valid regex');
        }

        if (preg_match('/^[a-z0-9_]{1,40}$/D', $name) !== 1) {
            throw InvalidCarrierDataException::field(self::class, 'name', 'must be lowercase letters, digits and underscores');
        }

        if (! in_array($kind, [self::TEXT, self::SECRET, self::HOST, self::EMAIL, self::PHONE], true)) {
            throw InvalidCarrierDataException::field(self::class, 'kind', 'unknown kind');
        }

        if (! in_array($section, [self::SECTION_ACCESS, self::SECTION_SENDER], true)) {
            throw InvalidCarrierDataException::field(self::class, 'section', 'unknown section');
        }

        if ($section === self::SECTION_SENDER && $kind === self::SECRET) {
            throw InvalidCarrierDataException::field(self::class, 'section', 'the sender section holds no secret');
        }

        if ($kind === self::HOST && $hostSuffixes === []) {
            throw InvalidCarrierDataException::field(self::class, 'hostSuffixes', 'a host field needs an allowlist');
        }
    }

    public function defaultFor(CourierEnvironment $environment): ?string
    {
        $value = $this->defaults[$environment->value] ?? null;

        return $value === null || ($this->kind === self::HOST && $this->cleanHost($value) === null) ? null : $value;
    }

    /** Does a value fit this field's pattern (always true for a field without one)? */
    public function accepts(string $value): bool
    {
        return $this->pattern === null || preg_match($this->pattern, $value) === 1;
    }

    public function isSender(): bool
    {
        return $this->section === self::SECTION_SENDER;
    }

    public function isSecret(): bool
    {
        return $this->kind === self::SECRET;
    }

    /** The cleaned host when $value is a bare hostname on this field's allowlist, else null. */
    public function cleanHost(string $value): ?string
    {
        return AllowedHost::clean($value, $this->hostSuffixes);
    }
}
