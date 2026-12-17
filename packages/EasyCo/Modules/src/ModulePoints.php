<?php

namespace EasyCo\Modules;

use Closure;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;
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
 * VAL-2e: ONE MODULE PER POINT. A point is a courier's seat (`assembler`, `panel` or `address_orders` for a courier code). The FIRST module that declares it keeps it, in the
 * order the modules boot; a second module that declares the same seat is REFUSED: nothing of its declaration is registered, a line is logged (codes only) and the «Модули» page shows
 * the conflict on that module's card (conflictsOf()). The same module declaring a seat twice is a no-op (the first declaration stands). Before 1.9 the last module silently replaced
 * the first, so which module's code ran depended on the boot order.
 *
 * The refused module has usually bound its own class under the same container key (`CarrierRegistration::assemblerKey()`) before it asked: left alone that binding would replace the
 * keeper's, and the keeper's licence would then guard the refused module's code. So, for the points whose keys the app named (ownsContainerKeys()), settle() puts the keeper's
 * binding back once the refused module has finished booting.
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

    /** @var array<string, array<string, string>> refused module => claim (`point|subject`) => the module that holds it */
    private array $refused = [];

    /** @var array<string, array<string, true>> module => the claims it holds (`point|subject`), not yet settled */
    private array $unsettled = [];

    /** @var array<string, Closure(string): list<string>> point => the container keys a claim of that point owns, for a subject */
    private array $keysOf = [];

    /** @var array<string, array<string, array{concrete: mixed, shared: bool}|null>> claim => container key => what the holder's boot left bound (null: nothing) */
    private array $kept = [];

    /** @param Closure(): ModuleGate $gate lazy: no module installed = the gate is never built */
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly Closure $gate,
        private readonly ?LoggerInterface $log = null,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Called by a module's provider. The first module to declare a point for a subject keeps it; a second module's declaration is refused (logged by codes, shown on its card, nothing
     * registered); the same module twice changes nothing. It never throws and returns nothing: a module that wants to know asks conflictsOf() (the core does).
     */
    public function provide(string $module, string $point, string $subject, ?string $feature = null): void
    {
        $claim = $point.'|'.$subject;
        $held = $this->provided[$claim] ?? null;

        if ($held === null) {
            $this->provided[$claim] = ['module' => $module, 'feature' => $feature];
            $this->unsettled[$module][$claim] = true;

            return;
        }

        if ($held['module'] === $module) {
            return;
        }

        if (! isset($this->refused[$module][$claim])) {
            $this->refused[$module][$claim] = $held['module'];
            $this->log?->warning('Module point refused: module='.self::code($module).' point='.self::code($point).' subject='.self::code($subject).' held_by='.self::code($held['module']));
        }
    }

    /**
     * The seats this module asked for and did not get: the point, the subject and the module that holds it. For the «Модули» page.
     *
     * @return list<array{point: string, subject: string, heldBy: string}>
     */
    public function conflictsOf(string $module): array
    {
        $out = [];

        foreach ($this->refused[$module] ?? [] as $claim => $heldBy) {
            [$point, $subject] = explode('|', $claim, 2);
            $out[] = ['point' => $point, 'subject' => $subject, 'heldBy' => $heldBy];
        }

        return $out;
    }

    /** The app names the container keys a point's claim owns (a courier's assembler key, its panel key), so a refused module's binding can be undone. A point with no keys owns none. */
    public function ownsContainerKeys(string $point, Closure $keysOf): void
    {
        $this->keysOf[$point] = $keysOf;
    }

    /**
     * Called by the registry once a module's provider has booted: remembers what the container holds for the keys of the claims this module KEPT, and puts the holder's binding back
     * over the one a module this one's REFUSED claims left. Nothing happens without a container or without named keys.
     */
    public function settle(string $module): void
    {
        if ($this->container === null) {
            return;
        }

        try {
            foreach (array_keys($this->unsettled[$module] ?? []) as $claim) {
                foreach ($this->keysOfClaim($claim) as $key) {
                    $binding = $this->container->getBindings()[$key] ?? null;
                    $this->kept[$claim][$key] = $binding === null ? null : ['concrete' => $binding['concrete'], 'shared' => (bool) $binding['shared']];
                }
            }
            unset($this->unsettled[$module]);

            foreach (array_keys($this->refused[$module] ?? []) as $claim) {
                foreach ($this->kept[$claim] ?? [] as $key => $binding) {
                    if ($binding === null) {
                        $this->container->offsetUnset($key);
                    } else {
                        $this->container->bind($key, $binding['concrete'], $binding['shared']);
                    }
                }
            }
        } catch (Throwable $e) {
            $this->log?->error('Module point bindings could not be settled for module='.self::code($module).': '.$e::class);
        }
    }

    /** @return list<string> */
    private function keysOfClaim(string $claim): array
    {
        [$point, $subject] = explode('|', $claim, 2);

        return isset($this->keysOf[$point]) ? ($this->keysOf[$point])($subject) : [];
    }

    /** A code as it goes into a log line: what a module chose is cut to letters, digits and `._-` (never a text, a path or a line break). */
    private static function code(string $value): string
    {
        return preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $value) === 1 ? $value : '?';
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
