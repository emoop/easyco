<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\ValidationException;

/**
 * VAL-4b: the ONE set of limits for a free text that staff write on an order, a refund, a block or a privacy request, and the check the service that
 * stores it makes. The form shows the same limits (`maxLength()` with these constants, `PlainText` / `PlainMultilineText`); the check here is what an
 * API, a command or a module cannot go round. Nothing is trimmed or rewritten, and stored texts are not touched.
 *
 *  - NOTE_MAX         a note in the order history (`order_events.reason`, `payment_refunds.paid_out_note`: TEXT columns)
 *  - REASON_MAX       a reason that can reach a VARCHAR(255): `payment_refunds.reason` / `deduction_reason` / `paid_out_reference`, `payments.settlement_reason`
 *  - LONG_REASON_MAX  the reason of an order block or of a privacy request (VARCHAR(500) columns)
 *
 * note() and reason() allow line breaks; line() is for a one-line field. null and '' are «nothing was said»: whether a text is required is the caller's rule.
 */
final class StaffText
{
    public const NOTE_MAX = 1000;

    public const REASON_MAX = 255;

    public const LONG_REASON_MAX = 500;

    /** @throws ValidationException */
    public static function note(?string $text, string $field = 'note'): void
    {
        self::check($text, self::NOTE_MAX, new PlainMultilineText, $field);
    }

    /** @throws ValidationException */
    public static function reason(?string $text, string $field = 'reason'): void
    {
        self::check($text, self::REASON_MAX, new PlainMultilineText, $field);
    }

    /** @throws ValidationException */
    public static function line(?string $text, int $max, string $field): void
    {
        self::check($text, $max, new PlainText, $field);
    }

    /** Not a Validator::make(): that skips the rules of a value that trims to nothing, however long it is. */
    private static function check(?string $text, int $max, ValidationRule $rule, string $field): void
    {
        if ($text === null || $text === '') {
            return;
        }

        $attribute = str_replace('_', ' ', $field);

        if (mb_strlen($text) > $max) {
            throw ValidationException::withMessages([$field => __('validation.max.string', ['attribute' => $attribute, 'max' => $max])]);
        }

        $rule->validate($field, $text, static function (string $message) use ($field, $attribute): void {
            // __() of a sentence the rule already translated gives it back with :attribute filled in; of a bare lang key, the translated sentence
            throw ValidationException::withMessages([$field => __($message, ['attribute' => $attribute])]);
        });
    }
}
