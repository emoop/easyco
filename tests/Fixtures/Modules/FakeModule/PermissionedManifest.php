<?php

namespace Tests\Fixtures\Modules\FakeModule;

use EasyCo\Modules\ModuleManifest;
use EasyCo\Modules\ModulePagePermission;

/** SEC-5d fixture: the fixture's manifest that also names the permission its pages need (`Manifest::$override['pagePermission']`). */
final class PermissionedManifest implements ModuleManifest, ModulePagePermission
{
    private readonly Manifest $base;

    public function __construct()
    {
        $this->base = new Manifest;
    }

    public function pagePermission(): string
    {
        $value = Manifest::$override['pagePermission'] ?? 'order_manage';

        return $value instanceof \Closure ? $value() : $value;
    }

    public function code(): string
    {
        return $this->base->code();
    }

    public function name(): string
    {
        return $this->base->name();
    }

    public function version(): string
    {
        return $this->base->version();
    }

    public function releasedOn(): string
    {
        return $this->base->releasedOn();
    }

    public function requiresModuleApi(): string
    {
        return $this->base->requiresModuleApi();
    }

    public function provider(): string
    {
        return $this->base->provider();
    }

    public function migrationsPath(): string
    {
        return $this->base->migrationsPath();
    }

    public function langPath(): string
    {
        return $this->base->langPath();
    }

    public function filamentPages(): array
    {
        return $this->base->filamentPages();
    }

    public function features(): array
    {
        return $this->base->features();
    }
}
