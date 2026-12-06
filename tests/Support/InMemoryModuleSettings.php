<?php

namespace Tests\Support;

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
}
