<?php

namespace EasyCo\Modules;

/**
 * The single place that answers «may feature X of module Y run now?». Module code asks here and nowhere else.
 *
 * Today (MOD-1) the answer is: yes for a feature the manifest lists, when the module is installed, compatible and enabled; no otherwise. The licence will
 * become one more input inside decide(); the signature stays, so no caller changes. Pure reads: no query, no network.
 */
final class ModuleGate
{
    public function __construct(private readonly ModuleRegistry $registry) {}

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

        return new GateDecision(true, GateReason::ALLOWED);
    }
}
