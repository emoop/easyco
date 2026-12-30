<?php

namespace Tests\Unit\Architecture;

/**
 * PAY-2: finds a string literal that IS the code of a built-in payment method (`'cash_on_delivery'`, `'bank_transfer'`) in a
 * PHP source, a Blade view or a JavaScript file. Used (and tested) by PaymentMethodLiteralTest.
 *
 * A hit is the WHOLE text of one literal. A longer text is not a method code and is not a hit: a lang key
 * (`'mail.bank_transfer.iban'`), a setting key (`'payment.bank_transfer.iban'`), a refusal code (`'bank_transfer_unpaid'`), an
 * array key such as `'cash_on_delivery_due'`. Comments are never a hit.
 */
final class PaymentMethodLiteralScanner
{
    public const CODES = ['cash_on_delivery', 'bank_transfer'];

    /** @return list<array{line: int, literal: string}> */
    public static function inPhp(string $source): array
    {
        $hits = [];

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && in_array(substr($token[1], 1, -1), self::CODES, true)) {
                $hits[] = ['line' => $token[2], 'literal' => $token[1]];
            }
        }

        return $hits;
    }

    /**
     * A Blade view or a JavaScript file: every quoted literal that is a code, comments removed first (line breaks kept).
     *
     * @return list<array{line: int, literal: string}>
     */
    public static function inText(string $source): array
    {
        $blank = static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n"));
        $code = (string) preg_replace_callback('~\{\{--.*?--\}\}|/\*.*?\*/~s', $blank, $source);
        $hits = [];

        foreach (explode("\n", $code) as $index => $line) {
            if (preg_match('~^\s*//~', $line) === 1) {
                continue;
            }

            if (preg_match_all('/([\'"`])(cash_on_delivery|bank_transfer)\1/', $line, $matches) > 0) {
                foreach ($matches[0] as $literal) {
                    $hits[] = ['line' => $index + 1, 'literal' => $literal];
                }
            }
        }

        return $hits;
    }
}
