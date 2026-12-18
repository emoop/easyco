<?php

namespace Example\Skeleton;

use EasyCo\Modules\ModuleManifest;

/**
 * What the module says about itself. The core builds this class with no arguments only to read these answers, so nothing here may query, bind, write or call out
 * (module-guide.md §1). `code()` must equal `extra.easyco-module.code` of composer.json.
 */
final class Manifest implements ModuleManifest
{
    public const CODE = 'skeleton';

    /** The release. The first heading of CHANGELOG.md names the same version, and the git tag is `v` + this. */
    public const VERSION = '1.0.0';

    /** The date of this release, written in at release time. */
    public const RELEASED_ON = '2026-12-18';

    /**
     * The lowest module API that has everything this module uses: the panel point (1.2), the styling kit (1.6) and `parcelWeightGrams` in the panel (1.7).
     * A literal (or a constant of this class) so that `easyco:check-module` can read it without running the module.
     */
    public const MODULE_API = '^1.7';

    public function code(): string
    {
        return self::CODE;
    }

    public function name(): string
    {
        return 'Skeleton module';
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function releasedOn(): string
    {
        return self::RELEASED_ON;
    }

    public function requiresModuleApi(): string
    {
        return self::MODULE_API;
    }

    public function provider(): string
    {
        return SkeletonServiceProvider::class;
    }

    /** '' = the module has no tables of its own. A module that has some points at its `database/migrations` folder here. */
    public function migrationsPath(): string
    {
        return '';
    }

    /** The folder with `bg/` and `en/`; the core loads it under the namespace = the module's code (`__('skeleton::messages.key')`). */
    public function langPath(): string
    {
        return dirname(__DIR__).'/resources/lang';
    }

    public function filamentPages(): array
    {
        return [];
    }

    /** The feature codes the licence gate can switch. None: this module is free and never asks the gate. */
    public function features(): array
    {
        return [];
    }
}
