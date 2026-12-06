<?php

namespace EasyCo\Modules;

/**
 * The outcome of a licence check. Carries only what may be shown or logged: the state, a plain detail and the NON-secret fields of a key that parsed
 * (key id, licence id, edition, domains, dates). Never the key text.
 */
final readonly class LicenceResult
{
    /** @param list<string> $domains */
    public function __construct(
        public LicenceState $state,
        public string $detail = '',
        public ?string $kid = null,
        public ?string $lic = null,
        public ?string $edition = null,
        public array $domains = [],
        public ?string $issuedOn = null,
        public ?string $updatesUntil = null,
    ) {}

    public function isLicensed(): bool
    {
        return $this->state === LicenceState::LICENSED;
    }
}
