<?php

namespace App\Services\Staff;

use RuntimeException;

/**
 * SEC-5c: StaffAdministration refused a change. Thrown before anything is written; the message is a translated sentence
 * (staff.refused.{reason}), and field() names the form field it belongs to (null: a notification, not a field error).
 */
final class StaffAdministrationRefused extends RuntimeException
{
    public const NO_PERMISSION = 'no_permission';

    public const ROLE_TOO_STRONG = 'role_too_strong';

    public const TARGET_TOO_STRONG = 'target_too_strong';

    public const OWN_ROLE = 'own_role';

    public const OWN_DEACTIVATE = 'own_deactivate';

    public const LAST_ADMINISTRATOR = 'last_administrator';

    public const EMAIL_TAKEN = 'email_taken';

    public const ROLE_NOT_FOUND = 'role_not_found';

    public const STAFF_NOT_FOUND = 'staff_not_found';

    public const ADMINISTRATOR_ROLE_MISSING = 'administrator_role_missing';

    public const PERMISSION_TOO_STRONG = 'permission_too_strong';

    public const PERMISSION_UNKNOWN = 'permission_unknown';

    public const SYSTEM_ROLE = 'system_role';

    // STAFF-2: the own-password change
    public const NO_ACTOR = 'no_actor';

    public const WRONG_CURRENT_PASSWORD = 'wrong_current_password';

    public const TOO_MANY_ATTEMPTS = 'too_many_attempts';

    public const PASSWORD_UNCHANGED = 'password_unchanged';

    public const PASSWORD_POLICY = 'password_policy';

    /** @param  string|null  $detail  a sentence of its own (the password policy's), shown instead of the reason's */
    public function __construct(public readonly string $reason, public readonly ?string $field = null, ?string $detail = null)
    {
        parent::__construct($detail ?? (string) __('staff.refused.'.$reason));
    }
}
