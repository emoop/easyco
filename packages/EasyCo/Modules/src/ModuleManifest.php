<?php

namespace EasyCo\Modules;

/**
 * What an installed module says about itself (paid-modules-design.md §2.2). SIDE-EFFECT FREE: no query, no binding, no file write, no network;
 * the core instantiates it with no arguments just to read these answers, before it knows whether the module may run at all.
 */
interface ModuleManifest
{
    /** The module's code: lower-case words joined by hyphens, e.g. `courier-pro`. Must equal `extra.easyco-module.code` of the package's composer.json. */
    public function code(): string;

    /** The name shown to the merchant. */
    public function name(): string;

    /** Semver of the module itself, e.g. `1.4.0`. */
    public function version(): string;

    /** The date of this release, `YYYY-MM-DD`, written in at release time (the licence of a later task compares it with the end of the key's update period). */
    public function releasedOn(): string;

    /** The range of the core's module API this module works with: `^1.0`, `~1.2` or `1.0`. */
    public function requiresModuleApi(): string;

    /** The module's service provider class: registered only when the module is enabled and compatible. */
    public function provider(): string;

    /** Absolute path of the module's migrations folder, or '' for none. Loaded for an installed, compatible module even when it is disabled (its data must stay readable). */
    public function migrationsPath(): string;

    /** Absolute path of the module's lang folder (`bg/`, `en/`), or '' for none. Loaded under the namespace = the module's code. */
    public function langPath(): string;

    /** @return list<class-string> Filament page classes, added to the admin panel only when the module is enabled and compatible. */
    public function filamentPages(): array;

    /** @return list<string> The closed list of feature codes the gate can switch, e.g. `waybills.create`. */
    public function features(): array;
}
