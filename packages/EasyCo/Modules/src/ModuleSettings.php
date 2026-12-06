<?php

namespace EasyCo\Modules;

/** The merchant's on/off switch of an installed module (site setting `modules.<code>.enabled`; the app implements this). Default after install: ON. */
interface ModuleSettings
{
    public function isEnabled(string $code): bool;

    public function setEnabled(string $code, bool $enabled): void;
}
