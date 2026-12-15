<?php

namespace EasyCo\Modules;

use Illuminate\Support\ServiceProvider;
use Throwable;

/** Instantiates a package's manifest class and checks every answer of it. Never throws: a broken manifest is a refused module with a reason. */
final class ManifestReader
{
    public const CODE_PATTERN = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';

    private const SEMVER = '/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$/';

    private const FEATURE = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$/';

    /** @param ?\Closure(string): bool $knownPermission SEC-5d: is this the value of one of the core's staff permissions? null = none is known, so a manifest that names one is refused */
    public function __construct(private readonly ?\Closure $knownPermission = null) {}

    /** @return ModuleManifest|ModuleReason */
    public function read(ModulePackage $package): ModuleManifest|ModuleReason
    {
        $class = $package->manifestClass;

        if (! class_exists($class)) {
            return new ModuleReason(ModuleReason::MANIFEST_MISSING, 'the manifest class '.$class.' does not exist (is the package autoloaded?)');
        }

        if (! is_subclass_of($class, ModuleManifest::class)) {
            return new ModuleReason(ModuleReason::MANIFEST_BROKEN, $class.' does not implement '.ModuleManifest::class);
        }

        try {
            $manifest = new $class;

            return $this->check($manifest, $package) ?? $manifest;
        } catch (Throwable $e) {
            return new ModuleReason(ModuleReason::MANIFEST_BROKEN, 'the manifest threw '.$e::class.': '.$e->getMessage());
        }
    }

    private function check(ModuleManifest $m, ModulePackage $package): ?ModuleReason
    {
        $broken = static fn (string $why): ModuleReason => new ModuleReason(ModuleReason::MANIFEST_BROKEN, $why);

        $code = $m->code();
        if (preg_match(self::CODE_PATTERN, $code) !== 1 || strlen($code) > 40) {
            return $broken('the code "'.$code.'" is not lower-case words joined by hyphens (at most 40 characters)');
        }
        if ($code !== $package->code) {
            return new ModuleReason(ModuleReason::CODE_MISMATCH, 'the manifest says "'.$code.'" but composer.json says "'.$package->code.'"');
        }
        if (trim($m->name()) === '') {
            return $broken('the name is empty');
        }
        if (preg_match(self::SEMVER, $m->version()) !== 1) {
            return $broken('the version "'.$m->version().'" is not a semver (1.2.3)');
        }
        if (! $this->isDate($m->releasedOn())) {
            return $broken('the release date "'.$m->releasedOn().'" is not a real date written YYYY-MM-DD');
        }
        if (! ModuleApiRange::isValid($m->requiresModuleApi())) {
            return $broken('the module API range "'.$m->requiresModuleApi().'" is not ^1.0, ~1.2 or 1.0');
        }
        $provider = $m->provider();
        if (! class_exists($provider) || ! is_subclass_of($provider, ServiceProvider::class)) {
            return $broken('the provider "'.$provider.'" is not a service provider class that exists');
        }
        foreach (['migrationsPath' => $m->migrationsPath(), 'langPath' => $m->langPath()] as $what => $path) {
            if ($path !== '' && ! is_dir($path)) {
                return $broken($what.' "'.$path.'" is not a folder');
            }
        }
        foreach ($m->filamentPages() as $page) {
            if (! is_string($page) || ! class_exists($page)) {
                return $broken('the Filament page "'.(is_string($page) ? $page : gettype($page)).'" does not exist');
            }
        }
        if ($m instanceof ModulePagePermission) {
            $permission = $m->pagePermission();

            if (! is_string($permission) || $permission === '' || $this->knownPermission === null || ! ($this->knownPermission)($permission)) {
                return $broken('the page permission "'.(is_string($permission) ? $permission : gettype($permission)).'" is not a permission of the core');
            }
        }
        foreach ($m->features() as $feature) {
            if (! is_string($feature) || preg_match(self::FEATURE, $feature) !== 1) {
                return $broken('the feature code "'.(is_string($feature) ? $feature : gettype($feature)).'" is not like waybills.create');
            }
        }

        return null;
    }

    private function isDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = \DateTimeImmutable::getLastErrors();

        return $parsed !== false && $parsed->format('Y-m-d') === $date && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0));
    }
}
