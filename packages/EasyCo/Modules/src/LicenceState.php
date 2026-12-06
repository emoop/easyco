<?php

namespace EasyCo\Modules;

/** What the licence check made of a module's key (paid-modules-design.md §3.4, §3.5). */
enum LicenceState: string
{
    /** A valid key for this module, this host and this version. */
    case LICENSED = 'licensed';

    /** No key stored (or the stored one cannot be read). */
    case MISSING = 'missing';

    /** Not a key we signed for this module: bad text, bad signature, unknown key id, wrong module, bad fields. */
    case INVALID = 'invalid';

    /** A valid key, but not for this shop's host (or a dev key on a public host). */
    case DOMAIN_MISMATCH = 'domain_mismatch';

    /** A valid key, but this module version was released after the key's `updates_until`. */
    case EXPIRED_FOR_VERSION = 'expired_for_version';
}
