<?php

namespace App\Settings\Contracts;

/**
 * SEC-5d: the READ-ONLY face of the site settings (module_api 1.5). It is what a module is given to read a setting of the core; there is no `set` and no `forget` on it,
 * and the object the container hands out for this interface (ReadOnlySiteSettings) has none either. A module WRITES only its own `modules.<code>.*`, through ModuleSettings.
 */
interface SiteSettingsReader
{
    public function get(string $key): ?string;

    /**
     * @param  list<string>  $keys
     * @return array<string, ?string> an entry for every requested key; a key that is not set is null
     */
    public function getMany(array $keys): array;
}
