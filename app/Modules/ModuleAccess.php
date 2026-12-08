<?php

namespace App\Modules;

use App\Filament\Pages\Settings\ModulesSettings;

/**
 * module_api 1.3: may the signed-in staff member manage modules (the «Модули» permission)? A module's admin page asks THIS, so it never names a core page class.
 * One rule for every module page: the permission that opens the «Модули» page.
 */
final class ModuleAccess
{
    public static function canManage(): bool
    {
        return ModulesSettings::canAccess();
    }
}
