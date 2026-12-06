<?php

namespace Tests\Support;

use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\LicenceChecker;
use EasyCo\Modules\LicenceStore;
use EasyCo\Modules\LicenceVerifier;
use EasyCo\Modules\ModuleGate;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSettings;
use Tests\Fixtures\Modules\FakeModule\Manifest;
use Tests\Fixtures\Modules\FakeModule\PointsProvider;
use Tests\Fixtures\Modules\FakeModule\Provider;

/**
 * The module API test kit's helper: builds a registry whose source is the REAL ComposerModuleSource, pointed at the fixture package folder instead of at
 * vendor/ (the closure is the only difference). Everything after that (reading composer.json, the manifest class, the checks, the boot) is the code a real
 * installed package goes through.
 */
trait FakeModules
{
    /** A module the test installs: its path stands in for composer's install path. */
    protected function fixturePath(): string
    {
        return dirname(__DIR__).'/Fixtures/Modules/FakeModule';
    }

    protected function resetFakeModule(): void
    {
        Manifest::$override = [];
        Provider::$registered = 0;
        Provider::$booted = 0;
        PointsProvider::reset();
    }

    /** @param list<array{name: string, path: ?string}>|null $packages null = the one fixture package */
    protected function registry(?ModuleSettings $settings = null, string $moduleApi = '1.0', ?array $packages = null, ?ArrayLogger $logger = null): ModuleRegistry
    {
        $packages ??= [['name' => 'fixture/fake-module', 'path' => $this->fixturePath()]];

        return new ModuleRegistry(
            new ComposerModuleSource(static fn (): array => $packages),
            $settings ?? new InMemoryModuleSettings,
            $moduleApi,
            $logger ?? new ArrayLogger,
        );
    }

    /** A gate whose licence check uses the given store and verifier (default: nothing stored, no public keys: every module is unlicensed). */
    protected function gate(ModuleRegistry $registry, ?LicenceStore $store = null, ?LicenceVerifier $verifier = null): ModuleGate
    {
        return new ModuleGate($registry, new LicenceChecker($store ?? new InMemoryLicenceStore, $verifier ?? new LicenceVerifier([], 'shop.example.bg')));
    }
}
