<?php

namespace Tests\Fixtures\Modules\FakeModule;

use EasyCo\Modules\ModuleManifest;

/** The fixture's manifest. `$override` lets a test break one answer at a time (and must be reset after: FakeModules::reset()). */
final class Manifest implements ModuleManifest
{
    /** @var array<string, mixed> */
    public static array $override = [];

    private function get(string $key, mixed $default): mixed
    {
        $value = array_key_exists($key, self::$override) ? self::$override[$key] : $default;

        return $value instanceof \Closure ? $value() : $value;
    }

    public function code(): string
    {
        return $this->get('code', 'fake-module');
    }

    public function name(): string
    {
        return $this->get('name', 'Fake module');
    }

    public function version(): string
    {
        return $this->get('version', '1.2.0');
    }

    public function releasedOn(): string
    {
        return $this->get('releasedOn', '2026-03-01');
    }

    public function requiresModuleApi(): string
    {
        return $this->get('requiresModuleApi', '^1.0');
    }

    public function provider(): string
    {
        return $this->get('provider', Provider::class);
    }

    public function migrationsPath(): string
    {
        return $this->get('migrationsPath', __DIR__.'/database/migrations');
    }

    public function langPath(): string
    {
        return $this->get('langPath', __DIR__.'/lang');
    }

    public function filamentPages(): array
    {
        return $this->get('filamentPages', [FakePage::class]);
    }

    public function features(): array
    {
        return $this->get('features', ['things.make', 'things.print']);
    }
}
