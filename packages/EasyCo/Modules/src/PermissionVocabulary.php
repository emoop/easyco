<?php

namespace EasyCo\Modules;

/** The core's list of staff permissions, as the module mechanism may ask it (the app implements this; the package does not know the Staff domain). */
interface PermissionVocabulary
{
    public function has(string $permission): bool;
}
