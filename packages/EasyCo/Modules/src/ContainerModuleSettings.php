<?php

namespace EasyCo\Modules;

use Illuminate\Contracts\Container\Container;

/** Resolves the app's ModuleSettings at the moment of each call (the app's store may be scoped to a request or a queue job; the registry is not). */
final class ContainerModuleSettings implements ModuleSettings
{
    public function __construct(private readonly Container $container) {}

    public function isEnabled(string $code): bool
    {
        return $this->container->make(ModuleSettings::class)->isEnabled($code);
    }

    public function setEnabled(string $code, bool $enabled): void
    {
        $this->container->make(ModuleSettings::class)->setEnabled($code, $enabled);
    }

    public function get(string $code, string $key): ?string
    {
        return $this->container->make(ModuleSettings::class)->get($code, $key);
    }

    public function set(string $code, string $key, string $value): void
    {
        $this->container->make(ModuleSettings::class)->set($code, $key, $value);
    }

    public function forget(string $code, string $key): void
    {
        $this->container->make(ModuleSettings::class)->forget($code, $key);
    }
}
