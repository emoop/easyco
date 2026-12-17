<?php

namespace App\Shipments;

use App\Rules\PlainText;
use Illuminate\Support\Facades\Log;

/**
 * VAL-2d (module_api 1.8): the default values a module declares for the fields of its own panel (`voucherInput.<key>`), checked by the core before it seeds them.
 *
 * A declaration is an array of key => value: at most 20 keys; a key is `[a-z][a-z0-9_]{0,31}`; a value is an int, a bool or a plain-text string (PlainText) of up to 100
 * characters. Whatever does not pass is IGNORED (the rest of the declaration stands) and one line is logged with a closed reason: never a key or a value. The core
 * only seeds what passes: it does not vouch for it, and the module's assembler still validates everything it receives.
 */
final class PanelDefaults
{
    public const MAX_KEYS = 20;

    public const MAX_STRING = 100;

    /** @return array<string, string|int|bool> */
    public static function from(mixed $declared): array
    {
        if ($declared === null) {
            return [];
        }

        if (! is_array($declared)) {
            return self::ignored('not_an_array');
        }

        $clean = [];
        $reasons = [];

        foreach ($declared as $key => $value) {
            if (count($clean) >= self::MAX_KEYS) {
                $reasons['too_many_keys'] = true;

                break;
            }

            if (! is_string($key) || preg_match(RefusedField::KEY_PATTERN, $key) !== 1) {
                $reasons['key_invalid'] = true;
            } elseif (! self::isAllowedValue($value)) {
                $reasons['value_invalid'] = true;
            } else {
                $clean[$key] = $value;
            }
        }

        foreach (array_keys($reasons) as $reason) {
            Log::warning('Panel defaults ignored.', ['reason' => $reason]);
        }

        return $clean;
    }

    private static function isAllowedValue(mixed $value): bool
    {
        return is_int($value) || is_bool($value) || (is_string($value) && mb_strlen($value) <= self::MAX_STRING && PlainText::passes($value));
    }

    /** @return array<never, never> */
    private static function ignored(string $reason): array
    {
        Log::warning('Panel defaults ignored.', ['reason' => $reason]);

        return [];
    }
}
