<?php

namespace App\Security\Lockout;

/**
 * STAFF-2: the lockout of the «current password» check on «Моят профил» (StaffAdministration::changeOwnPassword()). The same LoginLockout as the admin
 * login and the customer login, with a scope of its own: 5 wrong current passwords start a lock (5 min, then 30 min, then 24 h; config/security.php
 * `lockout`), a correct one resets the counter, the state lives in the cache only.
 *
 * KEYED BY THE STAFF ID alone: LoginLockout's second key part (the IP) is the fixed text below, so the limit follows the account, not the address of
 * the session. Unlike the admin login's lockout it is not governed by SECURITY_MODE: the check runs for a signed-in session, so there is no locked-out
 * owner to recover and a «log only» mode would leave the guess unlimited.
 */
final class OwnPasswordLockout extends LoginLockout
{
    /** the IP part of the key: the same for every address */
    public const ANY_ADDRESS = '-';

    /** the key is the staff id already: a second, per-account counter would only repeat it with other numbers */
    protected const COUNTS_PER_ACCOUNT = false;

    public function __construct()
    {
        parent::__construct('staff_password');
    }
}
