<?php

namespace App\Rules;

/**
 * STAFF-fix-1.1: the rules for a staff member's name and email, in ONE place, used by the staff form (StaffResource) and by
 * `staff:create-administrator`, so the console accepts exactly what the form accepts. The password has its own owner (PasswordRule).
 *
 * Name: required, at most 255 characters (the `staff.name` column). Email: required, Laravel's `email` rule (the same one the form's
 * ->email() adds), at most 254 characters (an address cannot be longer). Staff::create() still lower-cases and checks the email itself.
 */
final class StaffAccountFields
{
    public const NAME_MAX = 255;

    public const EMAIL_MAX = 254;

    /** @return list<string> */
    public static function name(): array
    {
        return ['required', 'string', 'max:'.self::NAME_MAX];
    }

    /** @return list<string> */
    public static function email(): array
    {
        return ['required', 'string', 'email', 'max:'.self::EMAIL_MAX];
    }

    /** @return array<string, string> the field names as the messages show them */
    public static function attributes(): array
    {
        return ['name' => (string) __('staff.fields.name'), 'email' => (string) __('staff.fields.email')];
    }
}
