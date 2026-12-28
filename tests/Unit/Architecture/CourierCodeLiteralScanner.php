<?php

namespace Tests\Unit\Architecture;

/**
 * VAL-2c: finds a string literal that IS the code of an integrated courier (`'boxnow'`, `'econt'`, `'speedy'`, any case) in a PHP source, a Blade view or a JavaScript file. Used by CourierCodeLiteralTest (and tested by it).
 *
 * A hit is the WHOLE text of one string literal: `$courier === 'boxnow'`, `['speedy' => 's']`, `in_array($c, ["econt"], true)`. Not a hit: a longer text that merely contains the word
 * (`'speedy_site_id'`, `'couriers.names.boxnow'`, `'boxnow.bg'`, `'BOX NOW'`), a comment, a docblock, and Blade comments `{{-- … --}}`. PHP is read with the tokenizer, so the text of a comment
 * is never a hit; a Blade view is read as text after its comments are removed, and every quoted literal in it is looked at.
 */
final class CourierCodeLiteralScanner
{
    public const CODES = ['boxnow', 'econt', 'speedy'];

    /** @return list<array{line: int, literal: string}> */
    public static function inPhp(string $source): array
    {
        $hits = [];

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $text = strtolower(substr($token[1], 1, -1));

                if (in_array($text, self::CODES, true)) {
                    $hits[] = ['line' => $token[2], 'literal' => $token[1]];
                }
            }
        }

        return $hits;
    }

    /** @return list<array{line: int, literal: string}> */
    public static function inBlade(string $source): array
    {
        // The comments go, the line breaks stay (so a line number is kept).
        $code = (string) preg_replace_callback('/\{\{--.*?--\}\}/s', static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n")), $source);
        $hits = [];

        foreach (explode("\n", $code) as $index => $line) {
            if (preg_match_all('/([\'"])(boxnow|econt|speedy)\1/i', $line, $matches) > 0) {
                foreach ($matches[0] as $literal) {
                    $hits[] = ['line' => $index + 1, 'literal' => $literal];
                }
            }
        }

        return $hits;
    }

    /**
     * A JavaScript file: every quoted literal ('…', "…", `…` without a placeholder) that is a code is a hit; line and block comments are removed first (line breaks kept). An object KEY written
     * without quotes (`boxnow: …`) is not a string literal and is not a hit: the script keys by message shape instead (storefront-courier-map.js).
     *
     * @return list<array{line: int, literal: string}>
     */
    public static function inJs(string $source): array
    {
        $code = (string) preg_replace_callback('~/\*.*?\*/~s', static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n")), $source);
        $hits = [];

        foreach (explode("\n", $code) as $index => $line) {
            // a // comment ends the line, unless the // is inside a quoted text (a URL): the literals are looked for before the first // that is outside quotes
            $line = (string) preg_replace('~^((?:[^\'"`/]|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|`(?:[^`\\\\]|\\\\.)*`|/(?!/))*)//.*$~', '$1', $line);

            if (preg_match_all('/([\'"`])(boxnow|econt|speedy)\1/i', $line, $matches) > 0) {
                foreach ($matches[0] as $literal) {
                    $hits[] = ['line' => $index + 1, 'literal' => $literal];
                }
            }
        }

        return $hits;
    }
}
