<?php

namespace EasyCo\Modules;

/** Why the gate said no (the licence reasons join this list in a later task). */
enum GateReason: string
{
    case ALLOWED = 'allowed';
    case NOT_INSTALLED = 'not_installed';
    case DISABLED = 'disabled';
    case INCOMPATIBLE = 'incompatible';
    case INVALID = 'invalid';
    case UNKNOWN_FEATURE = 'unknown_feature';
}
