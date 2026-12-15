<?php

namespace EasyCo\Modules;

/**
 * THE ONLY settings door of a module (module_api 1.5, SEC-5d), and the merchant's on/off switch of an installed module.
 *
 *  - isEnabled / setEnabled: the switch (site setting `modules.<code>.enabled`; default after install: ON). The «Модули» page writes it.
 *  - get / set / forget: a module's OWN settings, and only those: the WHOLE key `modules.<code>.<name>` for the module's own code. Any other key (`couriers.*`, `admin.*`,
 *    `modules.<another code>.*`), the reserved names `enabled` and `licence`, or a malformed key throws ModuleSettingRefused and nothing is read or written. See ModuleSettingKey.
 *    To READ a setting of the core a module uses the read-only SiteSettingsReader; there is no way to WRITE one.
 */
interface ModuleSettings
{
    public function isEnabled(string $code): bool;

    public function setEnabled(string $code, bool $enabled): void;

    /** @throws ModuleSettingRefused */
    public function get(string $code, string $key): ?string;

    /** @throws ModuleSettingRefused */
    public function set(string $code, string $key, string $value): void;

    /** @throws ModuleSettingRefused */
    public function forget(string $code, string $key): void;
}
