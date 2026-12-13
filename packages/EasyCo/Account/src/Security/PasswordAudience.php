<?php

namespace EasyCo\Account\Security;

/**
 * STAFF-fix-1: who a password belongs to. PasswordPolicy is ONE rule; only its minimum length depends on the audience.
 * Staff are the most privileged accounts, so they need 12 characters instead of a customer's 8 (counted in UTF-8 characters,
 * STAFF-fix-1.1). Every other rule (72-byte ceiling, not the email, not a common password) is the same for both.
 */
enum PasswordAudience: string
{
    case CUSTOMER = 'customer';
    case STAFF = 'staff';

    public function minCharacters(): int
    {
        return match ($this) {
            self::CUSTOMER => 8,
            self::STAFF => 12,
        };
    }
}
