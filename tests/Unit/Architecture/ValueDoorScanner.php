<?php

namespace Tests\Unit\Architecture;

use PhpToken;

/**
 * VAL-3: finds the ways around the three doors of §3.1 and §3.3 (the email value object, the phone number and its key, and the writes to an account row) in a PHP source.
 * Used by EmailAddressDoorTest, PhoneNumberDoorTest and AccountWriteDoorTest, and tested by them (each with its own cases).
 *
 * PHP is read with the tokenizer: the text of a comment or a docblock is never a hit. Heuristics are on purpose narrow and named in each method; a hit is a LINE and a short
 * description, never a judgement, so a new one fails a test until somebody looks at it.
 */
final class ValueDoorScanner
{
    /** @return list<PhpToken> the tokens without whitespace and comments */
    private static function tokens(string $source): array
    {
        return array_values(array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $t): bool => ! in_array($t->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_INLINE_HTML], true),
        ));
    }

    /**
     * EMAIL: `FILTER_VALIDATE_EMAIL`; `strtolower(` / `mb_strtolower(` whose argument mentions an email (`$email`, `'email'`, `->email`, `$mail`); Laravel's bare `email` rule
     * (a string rule list with an `email` segment, or an `'email'` element of a rule array on a line that also names `required` / `nullable` / `string`); Filament's `->email()` on a
     * form field (a statement with `::make(`, or on `$input` / `$field` / `$component`).
     *
     * @return list<array{line: int, what: string}>
     */
    public static function email(string $source): array
    {
        $t = self::tokens($source);
        $lines = explode("\n", $source);
        $hits = [];

        foreach ($t as $i => $token) {
            if ($token->id === T_STRING && $token->text === 'FILTER_VALIDATE_EMAIL') {
                $hits[] = ['line' => $token->line, 'what' => 'FILTER_VALIDATE_EMAIL'];
            }

            if ($token->id === T_STRING && in_array(strtolower($token->text), ['strtolower', 'mb_strtolower'], true) && ($t[$i + 1]->text ?? '') === '(' && ! in_array($t[$i - 1]->text ?? '', ['->', '::'], true)) {
                if (preg_match('/mail/i', self::arguments($t, $i + 1)) === 1) {
                    $hits[] = ['line' => $token->line, 'what' => 'lower-case of an email'];
                }
            }

            if ($token->id === T_CONSTANT_ENCAPSED_STRING) {
                $value = substr($token->text, 1, -1);

                if ($value !== 'email' && preg_match('/(^|\|)email(:[^|]*)?(\||$)/', $value) === 1) {
                    $hits[] = ['line' => $token->line, 'what' => "the email rule in a rule string ($value)"];
                }

                if ($value === 'email' && in_array($t[$i - 1]->text ?? '', ['[', ','], true) && in_array($t[$i + 1]->text ?? '', [',', ']'], true)
                    && preg_match('/[\'"](required|nullable|string)[\'"]/', $lines[$token->line - 1] ?? '') === 1) {
                    $hits[] = ['line' => $token->line, 'what' => "the email rule as an element of a rule array"];
                }
            }

            if ($token->id === T_STRING && $token->text === 'email' && ($t[$i - 1]->text ?? '') === '->' && ($t[$i + 1]->text ?? '') === '(' && ($t[$i + 2]->text ?? '') === ')'
                && self::isFormField($t, $i)) {
                $hits[] = ['line' => $token->line, 'what' => "Filament's ->email()"];
            }
        }

        return $hits;
    }

    /**
     * PHONE: `IdentityKeys::phone(` (gone); a `preg_replace(` that strips the non-digits (`\D`, `[^0-9]`, `[^\d]`) in a statement that names a phone; `new PhoneNumber(` and
     * `PhoneNumber::fromVerifiedParts(` (the one builder); `PhoneKey::forE164(` / `forUnverifiedDigits(` (the two internal key builders).
     *
     * @return list<array{line: int, what: string}>
     */
    public static function phone(string $source): array
    {
        $t = self::tokens($source);
        $hits = [];

        foreach ($t as $i => $token) {
            if ($token->id === T_STRING && $token->text === 'IdentityKeys' && ($t[$i + 1]->text ?? '') === '::' && ($t[$i + 2]->text ?? '') === 'phone' && ($t[$i + 3]->text ?? '') === '(') {
                $hits[] = ['line' => $token->line, 'what' => 'IdentityKeys::phone('];
            }

            if ($token->id === T_STRING && strtolower($token->text) === 'preg_replace' && ($t[$i + 1]->text ?? '') === '(' && ! in_array($t[$i - 1]->text ?? '', ['->', '::'], true)) {
                $first = $t[$i + 2] ?? null;

                if ($first !== null && $first->id === T_CONSTANT_ENCAPSED_STRING && preg_match('/\\\\D|\[\^0-9\]|\[\^\\\\d\]/', $first->text) === 1 && preg_match('/phone|tel\b|digits/i', self::statement($t, $i)) === 1) {
                    $hits[] = ['line' => $token->line, 'what' => 'a phone stripped to its digits'];
                }
            }

            if ($token->id === T_NEW && ($t[$i + 1]->text ?? '') === 'PhoneNumber' && ($t[$i + 2]->text ?? '') === '(') {
                $hits[] = ['line' => $token->line, 'what' => 'new PhoneNumber('];
            }

            if ($token->id === T_STRING && $token->text === 'PhoneNumber' && ($t[$i + 1]->text ?? '') === '::' && ($t[$i + 2]->text ?? '') === 'fromVerifiedParts') {
                $hits[] = ['line' => $token->line, 'what' => 'PhoneNumber::fromVerifiedParts('];
            }

            if ($token->id === T_STRING && $token->text === 'PhoneKey' && ($t[$i + 1]->text ?? '') === '::' && in_array($t[$i + 2]->text ?? '', ['forE164', 'forUnverifiedDigits'], true)) {
                $hits[] = ['line' => $token->line, 'what' => 'PhoneKey::'.$t[$i + 2]->text.'('];
            }
        }

        return $hits;
    }

    /**
     * ACCOUNT ROW WRITES: in a source that names `AccountModel` — `forceFill(`; an empty-argument `->save()` / `->push()` in a statement that names `AccountModel` or a variable called
     * `$account` / `$customer`; a write method (`update`, `delete`, `forceDelete`, `restore`, `create`, `insert`, `upsert`, `increment`, `decrement`, `fill`) in a statement that names
     * `AccountModel`. A repository's `->save($entity)` with an argument is the door, not a hit.
     *
     * @return list<array{line: int, what: string}>
     */
    public static function accountWrites(string $source): array
    {
        if (! str_contains($source, 'AccountModel')) {
            return [];
        }

        $t = self::tokens($source);
        $hits = [];

        foreach ($t as $i => $token) {
            if ($token->id !== T_STRING || ! in_array($t[$i - 1]->text ?? '', ['->', '::'], true) || ($t[$i + 1]->text ?? '') !== '(') {
                continue;
            }

            $statement = self::statement($t, $i);
            $name = $token->text;

            if ($name === 'forceFill') {
                $hits[] = ['line' => $token->line, 'what' => 'forceFill'];
            } elseif (in_array($name, ['save', 'push'], true) && ($t[$i + 2]->text ?? '') === ')' && preg_match('/AccountModel|\$account\b|\$customer\b/', $statement) === 1) {
                $hits[] = ['line' => $token->line, 'what' => '->'.$name.'() on the account model'];
            } elseif (in_array($name, ['update', 'delete', 'forceDelete', 'restore', 'create', 'insert', 'upsert', 'increment', 'decrement', 'fill'], true) && str_contains($statement, 'AccountModel')) {
                $hits[] = ['line' => $token->line, 'what' => '->'.$name.'( on AccountModel'];
            }
        }

        return $hits;
    }

    /**
     * POSTCODE: a `preg_*` call whose pattern is four digits (`\d{4}`, `\d{4,6}`, `[0-9]{4}`) in a statement that names a postcode (`postcode`, `postal`, `zip`); a `preg_replace` that strips
     * whitespace (`\s`, `\p{Z}`) in such a statement (a second normaliser); `BgPostcodes::isPostcode(` (the BG pattern's owner is asked by `PostalCodes` only); `new PostalCode(` and
     * `PostalCode::fromVerifiedParts(` (the one builder is `PostalCodes::parse`).
     *
     * @return list<array{line: int, what: string}>
     */
    public static function postalCode(string $source): array
    {
        $t = self::tokens($source);
        $hits = [];

        foreach ($t as $i => $token) {
            if ($token->id === T_STRING && preg_match('/^preg_(match|match_all|replace|replace_callback|split)$/i', $token->text) === 1 && ($t[$i + 1]->text ?? '') === '(' && ! in_array($t[$i - 1]->text ?? '', ['->', '::'], true)) {
                $first = $t[$i + 2] ?? null;
                $names = $first !== null && $first->id === T_CONSTANT_ENCAPSED_STRING && preg_match('/postcode|postal|zip/i', self::statement($t, $i)) === 1;

                if ($names && preg_match('/\\\\d\{4[,}]|\[0-9\]\{4[,}]/', $first->text) === 1) {
                    $hits[] = ['line' => $token->line, 'what' => 'a postcode pattern'];
                } elseif ($names && strtolower($token->text) === 'preg_replace' && preg_match('/\\\\s|\\\\p\{Z\}/', $first->text) === 1) {
                    $hits[] = ['line' => $token->line, 'what' => 'a postcode normaliser'];
                }
            }

            if ($token->id === T_STRING && $token->text === 'BgPostcodes' && ($t[$i + 1]->text ?? '') === '::' && ($t[$i + 2]->text ?? '') === 'isPostcode' && ($t[$i + 3]->text ?? '') === '(') {
                $hits[] = ['line' => $token->line, 'what' => 'BgPostcodes::isPostcode('];
            }

            if ($token->id === T_NEW && ($t[$i + 1]->text ?? '') === 'PostalCode' && ($t[$i + 2]->text ?? '') === '(') {
                $hits[] = ['line' => $token->line, 'what' => 'new PostalCode('];
            }

            if ($token->id === T_STRING && $token->text === 'PostalCode' && ($t[$i + 1]->text ?? '') === '::' && ($t[$i + 2]->text ?? '') === 'fromVerifiedParts') {
                $hits[] = ['line' => $token->line, 'what' => 'PostalCode::fromVerifiedParts('];
            }
        }

        return $hits;
    }

    /**
     * QUANTITY (VAL-4a): what reads or limits a quantity past `App\Services\Quantities`. An `(int)` cast or `intval()` of a variable or a key NAMED quantity / qty (a property of a
     * loaded row, `(int) $level->quantity`, is not input; a STOCK quantity has its own door, StockAdjuster); a Laravel rule list on a key named quantity; `max:99`; a literal 99 in a statement about a quantity or the cart line; a
     * `Quantity` built outside the factory.
     *
     * @return list<array{line: int, what: string}>
     */
    public static function quantity(string $source): array
    {
        $t = self::tokens($source);
        $hits = [];
        $named = '/\$\w*(quantity|qty)|[\'"][^\'" ]*(quantity|qty)[^\'" ]*[\'"]/i';
        // a STOCK quantity (`stock_quantity`) is not a requested one: it has its own door
        $names = static fn (string $text): bool => preg_match($named, (string) preg_replace('/[\$\'"]\w*stock\w*[\'"]?/i', '', $text)) === 1;

        foreach ($t as $i => $token) {
            $isIntval = $token->id === T_STRING && strtolower($token->text) === 'intval' && ($t[$i + 1]->text ?? '') === '(' && ! in_array($t[$i - 1]->text ?? '', ['->', '::'], true);

            if (($token->id === T_INT_CAST && $names(self::operand($t, $i + 1))) || ($isIntval && $names(self::arguments($t, $i + 1)))) {
                $hits[] = ['line' => $token->line, 'what' => 'an integer cast of a quantity'];
            }

            if ($token->id === T_CONSTANT_ENCAPSED_STRING) {
                if (preg_match('/max:99(?!\d)/', $token->text) === 1) {
                    $hits[] = ['line' => $token->line, 'what' => 'max:99'];
                }

                if (preg_match('/^.[^ ]*(quantity|qty)[^ ]*.$/i', $token->text) === 1 && $names($token->text) && ($t[$i + 1]->text ?? '') === '=>') {
                    $value = ($t[$i + 2]->text ?? '') === '[' ? self::operand($t, $i + 2) : ($t[$i + 2]->text ?? '');

                    if (preg_match('/[\'"|](required|sometimes|min:|max:)/', $value) === 1) {
                        $hits[] = ['line' => $token->line, 'what' => 'a quantity rule list'];
                    }
                }
            }

            if ($token->id === T_LNUMBER && $token->text === '99' && preg_match('/quantity|qty|cart_line/i', self::statement($t, $i)) === 1) {
                $hits[] = ['line' => $token->line, 'what' => 'the cap written as a number'];
            }

            if ($token->id === T_NEW && ($t[$i + 1]->text ?? '') === 'Quantity' && ($t[$i + 2]->text ?? '') === '(') {
                $hits[] = ['line' => $token->line, 'what' => 'new Quantity('];
            }

            if ($token->id === T_STRING && $token->text === 'Quantity' && ($t[$i + 1]->text ?? '') === '::' && ($t[$i + 2]->text ?? '') === 'fromVerifiedParts') {
                $hits[] = ['line' => $token->line, 'what' => 'Quantity::fromVerifiedParts('];
            }
        }

        return $hits;
    }

    /**
     * SELLABILITY (VAL-4a.2): a decision on the variation's «may be sold» flag past `App\Services\SellabilityPolicy`. A `->is_purchasable` read; a `->isPurchasable()` /
     * `->isEffectivelyPurchasable()` call; the column's name, bare or qualified (`'is_purchasable'`, `'v.is_purchasable'`), in a string that is not a form key: not an array key or
     * offset (`$data['is_purchasable']`), not a form component or filter name (`::make(`), not a translation key; `SellabilityPolicy::FLAG_COLUMN` used to query (`->where…(`).
     *
     * @return list<array{line: int, what: string}>
     */
    public static function sellability(string $source): array
    {
        $t = self::tokens($source);
        $hits = [];

        foreach ($t as $i => $token) {
            $before = $t[$i - 1]->text ?? '';
            $after = $t[$i + 1]->text ?? '';

            if ($token->id === T_STRING && in_array($before, ['->', '?->'], true)) {
                if ($token->text === 'is_purchasable' && $after !== '=') {
                    $hits[] = ['line' => $token->line, 'what' => '->is_purchasable'];
                }

                if (in_array($token->text, ['isPurchasable', 'isEffectivelyPurchasable'], true) && $after === '(') {
                    $hits[] = ['line' => $token->line, 'what' => '->'.$token->text.'()'];
                }
            }

            if ($token->id === T_CONSTANT_ENCAPSED_STRING && preg_match('/^.(\w+\.)?is_purchasable.$/', $token->text) === 1) {
                $isKey = $after === '=>' || ($before === '[' && $after === ']');
                $isName = $before === '(' && in_array($t[$i - 2]->text ?? '', ['make', '__'], true);

                if (! $isKey && ! $isName) {
                    $hits[] = ['line' => $token->line, 'what' => 'the flag as a column'];
                }
            }

            if ($token->id === T_STRING && $token->text === 'FLAG_COLUMN' && preg_match('/^(or)?where/i', self::calledName($t, $i)) === 1) {
                $hits[] = ['line' => $token->line, 'what' => 'FLAG_COLUMN in a condition'];
            }
        }

        return $hits;
    }

    /**
     * LISTED (VAL-4a.3): a decision on `catalog_visibility` past `App\Storefront\Visibility\StorefrontVisibility`. A `->catalog_visibility` read; a `->catalogVisibility()` call; the
     * column's name, bare or qualified, in a string that is not an array key or offset, a form component or filter name, or a translation key; `CatalogVisibility::VISIBLE` / `HIDDEN`;
     * `PRODUCT_VISIBILITY`.
     *
     * @return list<array{line: int, what: string}>
     */
    public static function listedDecision(string $source): array
    {
        $t = self::tokens($source);
        $hits = [];

        foreach ($t as $i => $token) {
            $before = $t[$i - 1]->text ?? '';
            $after = $t[$i + 1]->text ?? '';

            if ($token->id === T_STRING && in_array($before, ['->', '?->'], true)) {
                if ($token->text === 'catalog_visibility' && $after !== '=') {
                    $hits[] = ['line' => $token->line, 'what' => '->catalog_visibility'];
                }

                if ($token->text === 'catalogVisibility' && $after === '(') {
                    $hits[] = ['line' => $token->line, 'what' => '->catalogVisibility()'];
                }
            }

            if ($token->id === T_CONSTANT_ENCAPSED_STRING && preg_match('/^.(\w+\.)?catalog_visibility.$/', $token->text) === 1) {
                $isKey = $after === '=>' || ($before === '[' && $after === ']');
                $isName = $before === '(' && in_array($t[$i - 2]->text ?? '', ['make', '__'], true);

                if (! $isKey && ! $isName) {
                    $hits[] = ['line' => $token->line, 'what' => 'the visibility column'];
                }
            }

            if ($token->id === T_STRING && in_array($token->text, ['VISIBLE', 'HIDDEN'], true) && $before === '::' && str_ends_with($t[$i - 2]->text ?? '', 'CatalogVisibility')) {
                $hits[] = ['line' => $token->line, 'what' => 'CatalogVisibility::'.$token->text];
            }

            if ($token->id === T_STRING && $token->text === 'PRODUCT_VISIBILITY' && $before === '::') {
                $hits[] = ['line' => $token->line, 'what' => 'PRODUCT_VISIBILITY'];
            }
        }

        return $hits;
    }

    /**
     * REACHABLE (VAL-4a.3): who asks whether ONE product's page may open: `->reachable(` / `->isProductReachable(`. A list must never ask it (it holds hidden products).
     *
     * @return list<array{line: int, what: string}>
     */
    public static function reachableAsked(string $source): array
    {
        $t = self::tokens($source);
        $hits = [];

        foreach ($t as $i => $token) {
            if ($token->id === T_STRING && in_array($token->text, ['reachable', 'isProductReachable'], true) && in_array($t[$i - 1]->text ?? '', ['->', '?->', '::'], true) && ($t[$i + 1]->text ?? '') === '(') {
                $hits[] = ['line' => $token->line, 'what' => '->'.$token->text.'('];
            }
        }

        return $hits;
    }

    /**
     * ROUNDING (VAL-4c): percent-of-money maths and its rounding past `EasyCo\Pricing\Rounding`. In a statement that names money, a price, a discount, a refund, a percent or basis points: a call of `intdiv(` / `round(` /
     * `floor(` / `ceil(` / `bcdiv(` / `bcmul(`; the literal 10000 (the basis-points denominator) or `* 100` / `/ 100` (a percent); and a function named like a rounding helper (`roundedDivide`, `halfUp`, `percentOf`).
     * A hit is a LINE; the test pins how many each file may hold, with the reason (a size, a weight, a time, a ceiling written once…).
     *
     * @return list<array{line: int, what: string}>
     */
    public static function rounding(string $source): array
    {
        $t = self::tokens($source);
        $hits = [];
        $money = '/minor|money|amount|price|discount|refund|percent|basis|cost|tax|rate|total|share/i';

        foreach ($t as $i => $token) {
            $isCall = $token->id === T_STRING && ($t[$i + 1]->text ?? '') === '(' && ! in_array($t[$i - 1]->text ?? '', ['->', '?->', '::', 'function'], true);

            if ($isCall && in_array(strtolower($token->text), ['intdiv', 'round', 'floor', 'ceil', 'bcdiv', 'bcmul'], true) && preg_match($money, self::statement($t, $i)) === 1) {
                $hits[] = ['line' => $token->line, 'what' => $token->text.'( on money or a percent'];
            }

            if ($token->id === T_LNUMBER && $token->text === '10000' && preg_match($money, self::statement($t, $i)) === 1) {
                $hits[] = ['line' => $token->line, 'what' => '10000, the basis-points denominator'];
            }

            if ($token->id === T_LNUMBER && $token->text === '100' && (in_array($t[$i - 1]->text ?? '', ['*', '/'], true) || in_array($t[$i + 1]->text ?? '', ['*', '/'], true))
                && preg_match('/minor|money|amount|price|discount|refund|percent|basis|cost|tax|share/i', self::statement($t, $i)) === 1) {
                $hits[] = ['line' => $token->line, 'what' => '* 100 or / 100 on money or a percent'];
            }

            if ($token->id === T_FUNCTION && preg_match('/^(roundedDivide|halfUp|percentOf)$/i', $t[$i + 1]->text ?? '') === 1) {
                $hits[] = ['line' => $token->line, 'what' => 'a rounding helper of its own ('.$t[$i + 1]->text.')'];
            }
        }

        return $hits;
    }

    /** The name of the call whose argument list holds token `$i`, or '' when it is in none. */
    private static function calledName(array $t, int $i): string
    {
        $depth = 0;

        for ($k = $i - 1; $k >= 0 && $t[$k]->text !== ';'; $k--) {
            if ($t[$k]->text === ')') {
                $depth++;
            } elseif ($t[$k]->text === '(') {
                if ($depth === 0) {
                    return $t[$k - 1]->text ?? '';
                }

                $depth--;
            }
        }

        return '';
    }

    /** The text of the one operand that starts at token `$from`: up to the first `;`, `,`, closing bracket or binary operator outside its own brackets. */
    private static function operand(array $t, int $from): string
    {
        $depth = 0;
        $text = '';
        $ends = [';', ',', ')', ']', '?', ':', '+', '-', '*', '/', '.', '>', '<', '==', '===', '!=', '!==', '>=', '<=', '&&', '||', '??', '=>', '='];

        for ($k = $from; $k < count($t); $k++) {
            if ($depth === 0 && in_array($t[$k]->text, $ends, true)) {
                break;
            }

            if ($t[$k]->text === '(' || $t[$k]->text === '[') {
                $depth++;
            } elseif ($t[$k]->text === ')' || $t[$k]->text === ']') {
                $depth--;
            }

            $text .= $t[$k]->text.' ';
        }

        return $text;
    }

    /** The text of the arguments of the call whose opening bracket is `$open`. */
    private static function arguments(array $t, int $open): string
    {
        $depth = 0;
        $text = '';

        for ($k = $open; $k < count($t); $k++) {
            if ($t[$k]->text === '(') {
                $depth++;
            } elseif ($t[$k]->text === ')') {
                $depth--;

                if ($depth === 0) {
                    break;
                }
            }

            $text .= $t[$k]->text.' ';
        }

        return $text;
    }

    /** The text of the statement that holds token `$i`: from the previous `;`, `{` or `}` to the next `;`. */
    private static function statement(array $t, int $i): string
    {
        $from = $i;

        while ($from > 0 && ! in_array($t[$from - 1]->text, [';', '{', '}'], true)) {
            $from--;
        }

        $to = $i;

        while ($to < count($t) - 1 && $t[$to]->text !== ';') {
            $to++;
        }

        return implode(' ', array_map(static fn (PhpToken $x): string => $x->text, array_slice($t, $from, $to - $from + 1)));
    }

    /** Is the `->email()` at `$i` called on a form field: its statement holds `::make(`, or the variable before the chain is `$input`, `$field` or `$component`. */
    private static function isFormField(array $t, int $i): bool
    {
        if (str_contains(self::statement($t, $i), ':: make (')) {
            return true;
        }

        return in_array($t[$i - 2]->text ?? '', ['$input', '$field', '$component'], true);
    }
}
