<?php

namespace Tests\Fixtures\CheckModule\Broken\src;

use EasyCo\Modules\ModuleManifest;

/** VAL-2e fixture: asks for a module API this core does not have (manifest.api-range). */
final class Manifest implements ModuleManifest
{
    public function code(): string
    {
        return 'check-broken';
    }

    public function name(): string
    {
        return 'Broken module';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function releasedOn(): string
    {
        return '2026-12-17';
    }

    public function requiresModuleApi(): string
    {
        return '^2.0';
    }

    public function provider(): string
    {
        return Provider::class;
    }

    public function migrationsPath(): string
    {
        return dirname(__DIR__).'/database/migrations';
    }

    public function langPath(): string
    {
        return '';
    }

    public function filamentPages(): array
    {
        return [];
    }

    public function features(): array
    {
        return [];
    }
}
