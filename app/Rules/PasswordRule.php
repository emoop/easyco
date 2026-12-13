<?php

namespace App\Rules;

use Closure;
use EasyCo\Account\Security\PasswordAudience;
use EasyCo\Account\Security\PasswordPolicy;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * STAFF-fix-1: the Laravel/Filament boundary of PasswordPolicy (validation-architecture.md §3 «Password strength»). It has no rule of its own:
 * it calls PasswordPolicy::problem() with the audience and turns the problem code into that audience's message (`staff.password.*`,
 * `account.password.*`). Every Filament password field that writes a staff or customer password uses it
 * (tests/Unit/Architecture/PasswordFieldsUsePolicyTest), and `staff:create-administrator` calls message() so the console says the same.
 *
 * An EMPTY value never reaches validate(): this is not an implicit rule, so Laravel skips it for '' / null. «Required» is the field's own
 * ->required() (create), and an empty field on the edit form means «unchanged».
 */
final class PasswordRule implements ValidationRule
{
    private function __construct(
        private readonly PasswordAudience $audience,
        private readonly string $messages,
        private readonly string $email,
    ) {
    }

    /** @param  string  $email  the account's email, so the password may not be the same; '' when it is not known */
    public static function staff(string $email = ''): self
    {
        return new self(PasswordAudience::STAFF, 'staff.password', $email);
    }

    /** @param  string  $email  the account's email, so the password may not be the same; '' when it is not known */
    public static function customer(string $email = ''): self
    {
        return new self(PasswordAudience::CUSTOMER, 'account.password', $email);
    }

    /** the message for the first broken rule, null = acceptable */
    public function message(string $password): ?string
    {
        $problem = PasswordPolicy::problem($password, $this->email, $this->audience);

        return $problem === null ? null : __($this->messages.'.'.$problem);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $message = $this->message(is_string($value) ? $value : '');

        if ($message !== null) {
            $fail($message);
        }
    }
}
