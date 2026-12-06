<?php

namespace EasyCo\Modules;

/** Why the gate said no (one case per licence state). */
enum GateReason: string
{
    case ALLOWED = 'allowed';
    case NOT_INSTALLED = 'not_installed';
    case DISABLED = 'disabled';
    case INCOMPATIBLE = 'incompatible';
    case INVALID = 'invalid';
    case UNKNOWN_FEATURE = 'unknown_feature';
    case LICENCE_MISSING = 'licence_missing';
    case LICENCE_INVALID = 'licence_invalid';
    case LICENCE_DOMAIN_MISMATCH = 'licence_domain_mismatch';
    case LICENCE_EXPIRED_FOR_VERSION = 'licence_expired_for_version';
}
