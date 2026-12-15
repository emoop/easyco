<?php

namespace Tests\Support;

use EasyCo\Modules\ModuleSettingKey;
use EasyCo\Modules\ModuleSettings;

final class InMemoryModuleSettings implements ModuleSettings
{
    /** @param array<string, bool> $enabled */
    public function __construct(private array $enabled = []) {}

    public function isEnabled(string $code): bool
    {
        return $this->enabled[$code] ?? true;
    }

    public function setEnabled(string $code, bool $enabled): void
    {
        $this->enabled[$code] = $enabled;
    }

    /** @var array<string, string> */
    private array $values = [];

    public function get(string $code, string $key): ?string
    {
        return $this->values[ModuleSettingKey::of($code, $key)] ?? null;
    }

    public function set(string $code, string $key, string $value): void
    {
        $this->values[ModuleSettingKey::of($code, $key)] = $value;
    }

    public function forget(string $code, string $key): void
    {
        unset($this->values[ModuleSettingKey::of($code, $key)]);
    }
}
