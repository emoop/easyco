<?php

namespace App\Rules;

/**
 * STAFF-fix-1.1: the rules for a staff member's name and email, in ONE place, used by the staff form (StaffResource) and by
 * `staff:create-administrator`, so the console accepts exactly what the form accepts. The password has its own owner (PasswordRule).
 *
 * Name: required, at most 255 characters (the `staff.name` column). Email: required, the one email rule (ValidEmailAddress: a valid address of at most 254
 * characters). Staff::create() builds the same EmailAddress itself.
 */
final class StaffAccountFields
{
    public const NAME_MAX = 255;

    /** @return list<string> */
    public static function name(): array
    {
        return ['required', 'string', 'max:'.self::NAME_MAX];
    }

    /** @return list<string> */
    public static function email(): array
    {
        return ['required', 'string', new ValidEmailAddress()];
    }

    /** @return array<string, string> the field names as the messages show them */
    public static function attributes(): array
    {
        return ['name' => (string) __('staff.fields.name'), 'email' => (string) __('staff.fields.email')];
    }
}
