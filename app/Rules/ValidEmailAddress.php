<?php

namespace App\Rules;

use Closure;
use EasyCo\Values\EmailAddress;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * THE ONE email rule of forms, API requests and console arguments (VAL-3, validation-architecture.md §3.1). It has no pattern of its own: it asks
 * EasyCo\Values\EmailAddress, so the value that passes here is exactly the value the Account, Staff and Order domains accept. Bare `email` rules,
 * Filament's `->email()` and `FILTER_VALIDATE_EMAIL` are not used anywhere else (EmailAddressDoorTest).
 *
 * The rule checks the TRIMMED value (what is stored); the controller or the form then stores `EmailAddress::from($value)->value()`. A value longer than
 * 254 characters gets the «too long» message with the limit, any other refusal the ordinary «not an email address» one.
 */
final class ValidEmailAddress implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('validation.email')->translate();

            return;
        }

        if (strlen(EmailAddress::normalise($value)) > EmailAddress::MAX_LENGTH) {
            $fail('validation.max.string')->translate(['max' => EmailAddress::MAX_LENGTH]);

            return;
        }

        if (EmailAddress::tryFrom($value) === null) {
            $fail('validation.email')->translate();
        }
    }
}
