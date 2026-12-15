<?php

namespace EasyCo\Modules;

/**
 * SEC-5d: THE FENCE of a module's settings (module_api 1.5). The only site settings a module may read or write through ModuleSettings are its OWN:
 * `modules.<code>.<name>` for the code it passes, nothing else (`couriers.*`, `admin.*`, `modules.<another code>.*` are refused).
 *
 *   code      a module code as the manifest reader accepts it, and not `hints` (the core's own `modules.hints.*` switch);
 *   name      lower-case words, digits and underscores, dot-separated levels (`options.weight`), 100 characters at most;
 *   reserved  the first level `enabled` (the merchant's switch, written only on the «Модули» page) and `licence` (the licence key, written only by the core's licence store).
 *
 * Pure: no framework, no store. Every ModuleSettings implementation calls it before it touches anything.
 */
final class ModuleSettingKey
{
    public const MAX_NAME_LENGTH = 100;

    private const NAME = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$/D';

    private const RESERVED_FIRST_LEVELS = ['enabled', 'licence'];

    /** The core's own codes under `modules.`: no module may take them. */
    private const RESERVED_CODES = ['hints'];

    private function __construct() {}

    /** @param string $key the WHOLE key, `modules.<code>.<name>`: a short name is not guessed into place, a key of another namespace is refused */
    public static function of(string $code, string $key): string
    {
        if (preg_match(ManifestReader::CODE_PATTERN, $code) !== 1 || strlen($code) > 40 || in_array($code, self::RESERVED_CODES, true)) {
            throw new ModuleSettingRefused(ModuleSettingRefused::BAD_KEY);
        }

        $prefix = 'modules.'.$code.'.';

        if (! str_starts_with($key, $prefix)) {
            throw new ModuleSettingRefused(ModuleSettingRefused::NOT_OWN_KEY);
        }

        $name = substr($key, strlen($prefix));

        if ($name === '' || strlen($name) > self::MAX_NAME_LENGTH || preg_match(self::NAME, $name) !== 1) {
            throw new ModuleSettingRefused(ModuleSettingRefused::BAD_KEY);
        }

        if (in_array(explode('.', $name)[0], self::RESERVED_FIRST_LEVELS, true)) {
            throw new ModuleSettingRefused(ModuleSettingRefused::RESERVED);
        }

        return $prefix.$name;
    }
}
