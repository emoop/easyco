<?php

namespace EasyCo\Account\Security;

use EasyCo\Values\EmailAddress;

/**
 * ACC-1: the ONE password rule of the storefront accounts (register, reset, change): at least 8 CHARACTERS, at most 72 BYTES (bcrypt reads no
 * more than 72), not the email, not in the small local list of common passwords (resources/security/common-passwords.txt; checked
 * case-insensitively; no external service).
 *
 * STAFF-fix-1: the same rule for staff (admin panel create/edit, `staff:create-administrator`), configured by PasswordAudience: only the
 * minimum differs (12 characters for staff, 8 for customers). The Laravel/Filament boundary is App\Rules\PasswordRule.
 *
 * STAFF-fix-1.1 (owner decision): the MINIMUM counts characters (mb_strlen, UTF-8), so a Cyrillic letter is one, like a Latin one; the
 * MAXIMUM stays in bytes, because that is what bcrypt reads. Existing hashes are never re-checked.
 */
final class PasswordPolicy
{
    // the minimum is per audience, in characters: PasswordAudience::minCharacters()

    public const MAX_BYTES = 72;

    /** @var array<string, true>|null */
    private static ?array $common = null;

    /** @return string|null the key of the first broken rule (lang `account.password.*` for customers, `staff.password.*` for staff), null = acceptable */
    public static function problem(string $password, string $email = '', PasswordAudience $audience = PasswordAudience::CUSTOMER): ?string
    {
        if (mb_strlen($password, 'UTF-8') < $audience->minCharacters()) {
            return 'too_short';
        }

        if (strlen($password) > self::MAX_BYTES) {
            return 'too_long';
        }

        if ($email !== '' && mb_strtolower($password) === EmailAddress::normalise($email)) {
            return 'same_as_email';
        }

        if (isset(self::common()[mb_strtolower($password)])) {
            return 'common';
        }

        return null;
    }

    /** @return array<string, true> */
    private static function common(): array
    {
        if (self::$common === null) {
            $path = resource_path('security/common-passwords.txt');
            $lines = is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
            self::$common = array_fill_keys(array_map(static fn (string $line): string => mb_strtolower(trim($line)), $lines), true);
        }

        return self::$common;
    }
}
