<?php

namespace Tests\Support;

use EasyCo\Modules\LicenceStore;
use EasyCo\Modules\LicenceUnreadable;

class InMemoryLicenceStore implements LicenceStore
{
    /** @param array<string, string> $keys */
    public function __construct(public array $keys = [], public bool $unreadable = false) {}

    public function read(string $code): ?string
    {
        if ($this->unreadable) {
            throw new LicenceUnreadable;
        }

        return $this->keys[$code] ?? null;
    }

    public function write(string $code, string $keyText): void
    {
        $this->keys[$code] = $keyText;
    }

    public function forget(string $code): void
    {
        unset($this->keys[$code]);
    }
}
