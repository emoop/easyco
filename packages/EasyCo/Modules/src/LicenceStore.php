<?php

namespace EasyCo\Modules;

/** Where a module's key text is kept (the app encrypts it). */
interface LicenceStore
{
    /** @return string|null the key text, or null when none is stored. @throws LicenceUnreadable when something is stored that cannot be read back (e.g. the app key changed) */
    public function read(string $code): ?string;

    public function write(string $code, string $keyText): void;

    public function forget(string $code): void;
}
