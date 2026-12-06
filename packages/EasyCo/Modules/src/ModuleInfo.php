<?php

namespace EasyCo\Modules;

/**
 * One installed module and its state: what the «Модули» page lists. `manifest` is set unless the manifest could not be read or is broken
 * (state INVALID); `name`, `version` and `releasedOn` then fall back to the package name and ''.
 */
final readonly class ModuleInfo
{
    /** @param list<ModuleReason> $reasons empty for an ACTIVE module */
    public function __construct(
        public string $code,
        public string $package,
        public string $name,
        public string $version,
        public string $releasedOn,
        public ModuleState $state,
        public array $reasons = [],
        public ?ModuleManifest $manifest = null,
    ) {}

    public function isInstalled(): bool
    {
        return true;
    }

    /** The manifest is valid and its module API range fits the core (the module may be switched on or off). */
    public function isCompatible(): bool
    {
        return $this->state === ModuleState::ACTIVE || $this->state === ModuleState::DISABLED;
    }

    public function isEnabled(): bool
    {
        return $this->state === ModuleState::ACTIVE;
    }

    /** @return list<string> the module's feature codes ([] for a module with no usable manifest) */
    public function features(): array
    {
        return $this->manifest?->features() ?? [];
    }
}
