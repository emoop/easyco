<?php

namespace EasyCo\Modules;

use Closure;
use Throwable;

/**
 * The list of core extension points that a booted module provides (module-api.md §5, MOD-4). A module's provider binds what it brings (a container key) AND
 * declares it here, with the licensed feature that guards it (or none). The core never uses a binding that is not declared here, and never asks a module by
 * name: it asks «is this point usable for this subject?».
 *
 * Only an ACTIVE, compatible module boots its provider, so a disabled or incompatible module has declared nothing: the core default is used. For a declared
 * point with a feature, usable() asks the ModuleGate; an unlicensed answer is «not usable», so the core default runs, no exception. Ask the gate ONLY for
 * a point that CREATES something; printing, cancelling and status never go through here.
 *
 * Nothing in here throws: a gate that fails is «not usable».
 */
final class ModulePoints
{
    /** The assembler a courier's order is read with (X2). */
    public const ASSEMBLER = 'assembler';

    /** The panel the order block draws for a courier (X3). */
    public const PANEL = 'panel';

    /**
     * module_api 1.4: the module's assembler for this courier can build a waybill for a STREET-ADDRESS order, not only for an office or a locker. Declared with the
     * same feature as the assembler; the order page then offers the courier's one-click panel for an address order too (VoucherBlock::appliesTo). Without it
     * an address order has no panel until a voucher is live on it, exactly as before.
     */
    public const ADDRESS_ORDERS = 'address_orders';

    /** @var array<string, array{module: string, feature: ?string}> */
    private array $provided = [];

    /** @param Closure(): ModuleGate $gate lazy: no module installed = the gate is never built */
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly Closure $gate,
    ) {}

    /** Called by a module's provider. A second declaration of the same point and subject replaces the first (the last booted module wins; one module per courier is the intent). */
    public function provide(string $module, string $point, string $subject, ?string $feature = null): void
    {
        $this->provided[$point.'|'.$subject] = ['module' => $module, 'feature' => $feature];
    }

    /** Does any booted module declare this point for this subject (a hint line reads this: nothing declared = nothing to point at)? */
    public function isProvided(string $point, string $subject): bool
    {
        return isset($this->provided[$point.'|'.$subject]);
    }

    /** The code of the module that declared this point for this subject, or null (the core reads it for its journal; a module has no use for it). */
    public function moduleOf(string $point, string $subject): ?string
    {
        return $this->provided[$point.'|'.$subject]['module'] ?? null;
    }

    /** Declared, the module still ACTIVE, and (when the point has a feature) the gate allows it now. */
    public function usable(string $point, string $subject): bool
    {
        $entry = $this->provided[$point.'|'.$subject] ?? null;

        if ($entry === null) {
            return false;
        }

        try {
            if ($this->registry->find($entry['module'])?->state !== ModuleState::ACTIVE) {
                return false;
            }

            return $entry['feature'] === null || ($this->gate)()->allows($entry['module'], $entry['feature']);
        } catch (Throwable) {
            return false;
        }
    }
}
