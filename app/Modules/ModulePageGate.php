<?php

namespace App\Modules;

use App\Services\StaffPermissionPolicy;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Staff\Enums\Permission;

/**
 * SEC-5d (F6): THE CORE'S GATE AROUND EVERY PAGE A MODULE REGISTERS. A module's Filament page is added to the admin panel as it is; Filament's own default for a page is
 * «every signed-in staff member» (`canAccess()` is true unless the page says otherwise). This gate closes that default for module pages, and only for them:
 *
 *   access  = the staff member holds MODULES_MANAGE, unless the module's manifest names another permission for its pages (ModulePagePermission), and then that one;
 *   narrow  = the page's own `canAccess()` runs too (Filament does that itself, on mount and on every request), so a page can restrict further and can never widen:
 *             the two must BOTH say yes;
 *   closed  = no staff member signed in, a permission the core does not know, or a page that is not an ACTIVE module's: refused (fail closed).
 *
 * WHERE IT HOOKS: Livewire's `mount` (the page is opened) and `hydrate` (every later request of that page: a button, a field), for a component whose class is one of
 * the ACTIVE modules' pages (ModuleRegistry::pageOwner). A refusal is `abort(403)`, the same answer Filament gives a page whose `canAccess()` is false. The gate wraps the
 * page without subclassing it (a module's page may be `final`) and without the module's cooperation.
 *
 * It does not touch the pages of the core, and with no module installed it finds nothing and does nothing. LIMIT: it gates the pages a manifest LISTS
 * (`filamentPages()`), the only registration channel the module API offers; a module that registers a page by another means is outside this gate.
 */
final class ModulePageGate
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly StaffPermissionPolicy $staff,
    ) {}

    /** Hooks the gate into Livewire; called once from the app's provider. */
    public static function register(): void
    {
        $enforce = static function (object $component): void {
            app(self::class)->enforce($component::class);
        };

        \Livewire\on('mount', static function (object $component) use ($enforce): void {
            $enforce($component);
        });
        \Livewire\on('hydrate', static function (object $component) use ($enforce): void {
            $enforce($component);
        });
    }

    /** @return bool|null null = not a page of an active module (the gate has no say) */
    public function decide(string $pageClass): ?bool
    {
        $owner = $this->registry->pageOwner($pageClass);

        if ($owner === null) {
            return null;
        }

        $permission = $owner['permission'] === null ? Permission::MODULES_MANAGE : Permission::tryFrom($owner['permission']);

        return $permission !== null && $this->staff->may($permission);
    }

    public function enforce(string $pageClass): void
    {
        abort_if($this->decide($pageClass) === false, 403);
    }
}
