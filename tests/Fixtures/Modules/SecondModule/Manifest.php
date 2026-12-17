<?php

namespace Tests\Fixtures\Modules\SecondModule;

use EasyCo\Modules\ModuleManifest;

/** VAL-2e fixture: a module that boots after the fake module and asks for the same seats of the same courier. */
final class Manifest implements ModuleManifest
{
    public function code(): string
    {
        return 'second-module';
    }

    public function name(): string
    {
        return 'Second module';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function releasedOn(): string
    {
        return '2026-03-02';
    }

    public function requiresModuleApi(): string
    {
        return '^1.4';
    }

    public function provider(): string
    {
        return SecondProvider::class;
    }

    public function migrationsPath(): string
    {
        return '';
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
