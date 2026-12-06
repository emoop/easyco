<?php

namespace EasyCo\Modules;

use Closure;
use Composer\InstalledVersions;

/**
 * Installed packages of composer type `easyco-module`, read through Composer\InstalledVersions: no folder is scanned, nothing outside the
 * install paths composer itself recorded (vendor/) is read. For each package ONLY its composer.json is read here; the manifest class is
 * instantiated later by the registry.
 */
final class ComposerModuleSource implements ModuleSource
{
    public const TYPE = 'easyco-module';

    /**
     * @param  (Closure(): list<array{name: string, path: ?string}>)|null  $installed  null = ask Composer; a test passes its own list (same reading of composer.json after that)
     */
    public function __construct(private readonly ?Closure $installed = null) {}

    public function packages(): array
    {
        $found = [];

        foreach ($this->installed() as $package) {
            $found[] = $this->read($package['name'], $package['path']);
        }

        return $found;
    }

    /** @return list<array{name: string, path: ?string}> */
    private function installed(): array
    {
        if ($this->installed !== null) {
            return ($this->installed)();
        }

        if (! class_exists(InstalledVersions::class)) {
            return [];
        }

        $list = [];
        foreach (InstalledVersions::getInstalledPackagesByType(self::TYPE) as $name) {
            $list[] = ['name' => $name, 'path' => InstalledVersions::getInstallPath($name)];
        }

        return $list;
    }

    private function read(string $name, ?string $path): ModulePackage|ModuleSourceProblem
    {
        $file = $path === null ? null : rtrim($path, '/\\').DIRECTORY_SEPARATOR.'composer.json';

        if ($file === null || ! is_file($file)) {
            return new ModuleSourceProblem($name, 'the package has no composer.json at its install path');
        }

        $json = json_decode((string) file_get_contents($file), true);
        $extra = is_array($json) ? ($json['extra'][self::TYPE] ?? null) : null;

        if (! is_array($extra)) {
            return new ModuleSourceProblem($name, 'composer.json has no extra.easyco-module');
        }

        $code = $extra['code'] ?? null;
        $manifest = $extra['manifest'] ?? null;

        if (! is_string($code) || $code === '' || ! is_string($manifest) || $manifest === '') {
            return new ModuleSourceProblem($name, 'extra.easyco-module needs a "code" and a "manifest" class');
        }

        return new ModulePackage($name, $code, ltrim($manifest, '\\'));
    }
}
