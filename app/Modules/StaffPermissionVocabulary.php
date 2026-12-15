<?php

namespace App\Modules;

use EasyCo\Modules\PermissionVocabulary;
use EasyCo\Staff\Enums\Permission;

/** The module mechanism's view of the Staff permission list: a name is known only if it is the value of a case of Permission (SEC-5d). */
final class StaffPermissionVocabulary implements PermissionVocabulary
{
    public function has(string $permission): bool
    {
        return Permission::tryFrom($permission) !== null;
    }
}
