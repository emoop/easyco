<?php

namespace EasyCo\Modules;

/**
 * The single place that answers «may feature X of module Y run now?». Module code asks here and nowhere else.
 *
 * The answer is yes for a feature the manifest lists, when the module is installed, compatible, enabled AND licensed (LicenceChecker, offline); no otherwise,
 * with the reason. A module asks ONLY for features that need a licence (module-api.md): printing, cancelling and reading existing data never ask.
 * No network; the licence state is memoised per request.
 */
final class ModuleGate
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly LicenceChecker $licence,
    ) {}

    public function allows(string $module, string $feature): bool
    {
        return $this->decide($module, $feature)->allowed;
    }

    public function decide(string $module, string $feature): GateDecision
    {
        $info = $this->registry->find($module);

        if ($info === null) {
            return new GateDecision(false, GateReason::NOT_INSTALLED);
        }

        $refused = match ($info->state) {
            ModuleState::INVALID => GateReason::INVALID,
            ModuleState::INCOMPATIBLE => GateReason::INCOMPATIBLE,
            ModuleState::DISABLED => GateReason::DISABLED,
            ModuleState::ACTIVE => null,
        };

        if ($refused !== null) {
            return new GateDecision(false, $refused);
        }

        if (! in_array($feature, $info->features(), true)) {
            return new GateDecision(false, GateReason::UNKNOWN_FEATURE);
        }

        $licence = $this->licence->check($info);
        if (! $licence->isLicensed()) {
            return new GateDecision(false, match ($licence->state) {
                LicenceState::MISSING => GateReason::LICENCE_MISSING,
                LicenceState::INVALID => GateReason::LICENCE_INVALID,
                LicenceState::DOMAIN_MISMATCH => GateReason::LICENCE_DOMAIN_MISMATCH,
                LicenceState::EXPIRED_FOR_VERSION => GateReason::LICENCE_EXPIRED_FOR_VERSION,
                LicenceState::LICENSED => GateReason::ALLOWED,
            });
        }

        return new GateDecision(true, GateReason::ALLOWED);
    }
}
