<?php

namespace EasyCo\Modules\Providers;

use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\ContainerModuleSettings;
use EasyCo\Modules\ModuleGate;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSettings;
use EasyCo\Modules\ModuleSource;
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
        ));

        $this->app->singleton(ModuleGate::class);
    }
}
