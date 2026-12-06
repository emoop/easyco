<?php

namespace EasyCo\Modules;

/** What the registry made of an installed package. (A module that is not installed is simply not in the list.) */
enum ModuleState: string
{
    /** Installed, compatible, switched on: its provider is registered, its pages are in the panel. */
    case ACTIVE = 'active';

    /** Installed, compatible, switched off: its migrations and lang are loaded, nothing else runs. */
    case DISABLED = 'disabled';

    /** Installed, but the module API it asks for is not the core's: nothing of it is registered. */
    case INCOMPATIBLE = 'incompatible';

    /** Installed, but its manifest is missing or broken: nothing of it is registered. */
    case INVALID = 'invalid';
}
