<?php

namespace App\Filament\Support;

use EasyCo\Staff\Persistence\Eloquent\RoleModel;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;

/**
 * STAFF-fix-1.1: the name of a role as the admin shows it. A SYSTEM role shows its translated label, keyed by its stable code
 * (StaffSystemRolesSeeder::CODES => lang `roles.system.<code>`); a role the merchant created shows its name exactly as typed,
 * even if that name happens to be «Administrator». The stored name never changes.
 */
final class RoleLabel
{
    public static function of(?RoleModel $role): string
    {
        if ($role === null) {
            return '';
        }

        $code = StaffSystemRolesSeeder::codeOf((string) $role->name, (bool) $role->is_system);

        return $code === null ? (string) $role->name : (string) __('roles.system.'.$code);
    }

    /** @return array<int|string, string> id => label, for a role select */
    public static function options(): array
    {
        return RoleModel::query()->orderBy('id')->get()->mapWithKeys(static fn (RoleModel $role): array => [$role->id => self::of($role)])->all();
    }
}
