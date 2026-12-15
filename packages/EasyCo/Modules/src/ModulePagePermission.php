<?php

namespace EasyCo\Modules;

/**
 * OPTIONAL, next to ModuleManifest (module_api 1.5, SEC-5d): a manifest that implements this names the staff permission its Filament pages need.
 *
 * The core gates EVERY page a module registers (ModuleManifest::filamentPages()): a staff member opens it only if they hold `MODULES_MANAGE` (the permission that opens
 * the «Модули» page), or, when the manifest implements this, the permission it names. The name is the value of a permission the core knows (`order_manage`, `modules_manage`, ...);
 * an unknown name refuses the whole module at load with a clear reason. A page's own `canAccess()` still runs after the core's gate and can only narrow, never widen.
 *
 * Side-effect free, like the rest of the manifest.
 */
interface ModulePagePermission
{
    /** The value of one of the core's staff permissions, e.g. `order_manage`. */
    public function pagePermission(): string;
}
