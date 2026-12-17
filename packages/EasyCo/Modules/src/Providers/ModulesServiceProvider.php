<?php

namespace EasyCo\Modules\Providers;

use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\ContainerModuleSettings;
use EasyCo\Modules\LicenceChecker;
use EasyCo\Modules\LicenceHost;
use EasyCo\Modules\LicenceStore;
use EasyCo\Modules\LicenceVerifier;
use EasyCo\Modules\ManifestReader;
use EasyCo\Modules\ModuleGate;
use EasyCo\Modules\ModulePoints;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSettings;
use EasyCo\Modules\ModuleSource;
use EasyCo\Modules\PermissionVocabulary;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Registers the registry and the gate. It does NOT boot any module: the app calls ModuleRegistry::boot() from its own provider, after the packages' providers.
 * The `ModuleSettings` binding belongs to the app (it owns the site settings).
 */
class ModulesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ModuleSource::class, ComposerModuleSource::class);

        $this->app->singleton(ModuleRegistry::class, fn ($app): ModuleRegistry => new ModuleRegistry(
            $app->make(ModuleSource::class),
            // lazy: no module installed = the settings store is never touched
            new ContainerModuleSettings($app),
            (string) config('easyco.module_api', '1.0'),
            $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null,
            // SEC-5d: lazy again: the vocabulary is asked only for a manifest that names a page permission
            new ManifestReader($app->bound(PermissionVocabulary::class) ? static fn (string $permission): bool => $app->make(PermissionVocabulary::class)->has($permission) : null),
        ));

        // The licence: public keys from config (empty = every key is invalid), the shop's host from APP_URL. Scoped: one memo per request / queue job.
        $this->app->scoped(LicenceVerifier::class, fn (): LicenceVerifier => new LicenceVerifier(
            (array) config('easyco.licence_public_keys', []),
            LicenceHost::of((string) config('app.url')),
        ));
        $this->app->scoped(LicenceChecker::class, fn ($app): LicenceChecker => new LicenceChecker($app->make(LicenceStore::class), $app->make(LicenceVerifier::class)));
        $this->app->scoped(ModuleGate::class);

        // MOD-4: the extension points the booted modules declare (X2, X3). One list per process; the gate is resolved only when a gated point is asked.
        $this->app->singleton(ModulePoints::class, fn ($app): ModulePoints => new ModulePoints(
            $app->make(ModuleRegistry::class),
            fn (): ModuleGate => $app->make(ModuleGate::class),
            $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null,
            $app,
        ));
    }
}
