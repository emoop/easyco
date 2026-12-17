<?php

namespace Tests\Fixtures\CheckModule\Clean\src;

use EasyCo\Modules\ModuleManifest;

/** VAL-2e fixture: a clean module. The namespace segment `src` is the folder, so the file is PSR-4 for the core's `Tests\` too. */
final class Manifest implements ModuleManifest
{
    public const API = '^1.9';

    public function code(): string
    {
        return 'check-clean';
    }

    public function name(): string
    {
        return 'Clean module';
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
        return self::API;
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
        return ['things.make'];
    }
}
