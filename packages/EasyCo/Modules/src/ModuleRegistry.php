<?php

namespace EasyCo\Modules;

use Illuminate\Contracts\Foundation\Application;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The core's list of installed modules and the one place that boots them (paid-modules-design.md §2.3, §4.4). It knows NO module by name: everything comes
 * from the source (installed packages of type `easyco-module`) and each manifest.
 *
 *  - modules():  every installed module with its state and reasons (what the «Модули» page reads). Read once per process; with no module installed this
 *                touches no database and no file.
 *  - boot():     for a compatible module: migrations and lang; and, only when it is also enabled, its provider. Never throws: a module that fails is logged
 *                and skipped, the shop boots.
 *  - filamentPages(): the page classes of the ACTIVE modules, for the admin panel (X4).
 */
final class ModuleRegistry
{
    /** @var list<ModuleInfo>|null */
    private ?array $modules = null;

    private bool $booted = false;

    public function __construct(
        private readonly ModuleSource $source,
        private readonly ModuleSettings $settings,
        private readonly string $moduleApi,
        private readonly ?LoggerInterface $log = null,
        private readonly ManifestReader $reader = new ManifestReader,
    ) {}

    /** The module API version of this core (what a module's range is compared with). */
    public function moduleApi(): string
    {
        return $this->moduleApi;
    }

    /** @return list<ModuleInfo> */
    public function modules(): array
    {
        return $this->modules ??= $this->discover();
    }

    public function find(string $code): ?ModuleInfo
    {
        foreach ($this->modules() as $module) {
            if ($module->code === $code) {
                return $module;
            }
        }

        return null;
    }

    /** @return list<class-string> Filament pages of the active modules; the panel adds them without knowing whose they are. */
    public function filamentPages(): array
    {
        $pages = [];

        foreach ($this->modules() as $module) {
            if ($module->state === ModuleState::ACTIVE && $module->manifest !== null) {
                array_push($pages, ...$module->manifest->filamentPages());
            }
        }

        return $pages;
    }

    /**
     * SEC-5d: which module a page class belongs to, and the permission its manifest names for its pages (null = the default, MODULES_MANAGE). Only the pages of ACTIVE
     * modules; any other class is null. The core's gate around module pages (App\Modules\ModulePageGate) asks this.
     *
     * @return array{module: string, permission: ?string}|null
     */
    public function pageOwner(string $pageClass): ?array
    {
        foreach ($this->modules() as $module) {
            if ($module->state === ModuleState::ACTIVE && $module->manifest !== null && in_array($pageClass, $module->manifest->filamentPages(), true)) {
                return ['module' => $module->code, 'permission' => $module->manifest instanceof ModulePagePermission ? $module->manifest->pagePermission() : null];
            }
        }

        return null;
    }

    /** Boots every compatible module once. Called from the app's provider, after the packages' own providers. */
    public function boot(Application $app): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        foreach ($this->modules() as $module) {
            if (! $module->isCompatible() || $module->manifest === null) {
                continue;
            }

            try {
                $this->bootOne($app, $module, $module->manifest);
            } catch (Throwable $e) {
                $this->log?->error('Module "'.$module->code.'" failed to boot and was skipped: '.$e::class.': '.$e->getMessage());
            }
        }
    }

    private function bootOne(Application $app, ModuleInfo $module, ModuleManifest $manifest): void
    {
        // Always, for an installed compatible module, whatever the switch: its data and words must stay readable.
        if ($manifest->migrationsPath() !== '') {
            $app->make('migrator')->path($manifest->migrationsPath());
        }
        if ($manifest->langPath() !== '') {
            $app->make('translator')->addNamespace($module->code, $manifest->langPath());
        }

        if ($module->state === ModuleState::ACTIVE) {
            $app->register($manifest->provider());
            // VAL-2e: one module per point: what this module's boot left bound under a seat another module holds is undone
            $app->make(ModulePoints::class)->settle($module->code);
        }
    }

    /** @return list<ModuleInfo> */
    private function discover(): array
    {
        $found = [];
        $seen = [];

        foreach ($this->source->packages() as $candidate) {
            if ($candidate instanceof ModuleSourceProblem) {
                $found[] = $this->refuse($candidate->package, $candidate->package, new ModuleReason(ModuleReason::SOURCE, $candidate->message), ModuleState::INVALID);

                continue;
            }

            if (isset($seen[$candidate->code])) {
                $found[] = $this->refuse($candidate->package, $candidate->code.' ('.$candidate->package.')', new ModuleReason(ModuleReason::DUPLICATE_CODE, 'the code "'.$candidate->code.'" is already used by '.$seen[$candidate->code]), ModuleState::INVALID);

                continue;
            }
            $seen[$candidate->code] = $candidate->package;

            $manifest = $this->reader->read($candidate);

            if ($manifest instanceof ModuleReason) {
                $found[] = $this->refuse($candidate->code, $candidate->package, $manifest, ModuleState::INVALID);

                continue;
            }

            $found[] = $this->classify($candidate, $manifest);
        }

        return $found;
    }

    private function classify(ModulePackage $package, ModuleManifest $manifest): ModuleInfo
    {
        $make = static fn (ModuleState $state, array $reasons): ModuleInfo => new ModuleInfo($manifest->code(), $package->package, $manifest->name(), $manifest->version(), $manifest->releasedOn(), $state, $reasons, $manifest);

        if (! ModuleApiRange::satisfies($manifest->requiresModuleApi(), $this->moduleApi)) {
            $reason = new ModuleReason(ModuleReason::API_RANGE, 'asks for module API '.$manifest->requiresModuleApi().', this core has '.$this->moduleApi);
            $this->log?->warning('Module "'.$manifest->code().'" is incompatible and not registered: '.$reason->detail);

            return $make(ModuleState::INCOMPATIBLE, [$reason]);
        }

        if (! $this->isEnabled($manifest->code())) {
            return $make(ModuleState::DISABLED, [new ModuleReason(ModuleReason::DISABLED, 'switched off in «Модули»')]);
        }

        return $make(ModuleState::ACTIVE, []);
    }

    /** Default ON after install. A settings store that cannot be read yet (a fresh database, before `migrate`) means the default, never a broken boot. */
    private function isEnabled(string $code): bool
    {
        try {
            return $this->settings->isEnabled($code);
        } catch (Throwable) {
            return true;
        }
    }

    private function refuse(string $code, string $label, ModuleReason $reason, ModuleState $state): ModuleInfo
    {
        $this->log?->warning('Module "'.$label.'" is refused: '.$reason->code.': '.$reason->detail);

        return new ModuleInfo($code, $label, $label, '', '', $state, [$reason]);
    }
}
