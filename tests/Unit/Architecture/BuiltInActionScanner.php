<?php

namespace Tests\Unit\Architecture;

/**
 * SEC-5e (F11): finds the calls of Filament's BUILT-IN actions (`DeleteAction::make()`, `EditAction::make()` …) in a PHP source and the methods chained on each. Used by
 * BuiltInActionsAreAuthorizedTest (and tested by it).
 *
 * A built-in action asks the Resource's `get*AuthorizationResponse()` for its right, and without a policy Filament answers «yes»; a Resource that uses
 * AuthorizesViaStaffPermission answers from the staff permission instead. A built-in action outside such a Resource (a custom Page, a widget, a relation manager)
 * has no answer of its own and must carry `->authorize(…)`, `->visible(…)` or `->hidden(…)` on the very call.
 *
 * PHP is read with the tokenizer: a comment or a docblock that names an action is never a hit, and the chain is read call by call with balanced brackets, so a
 * closure, a string with a bracket in it or a line break inside the chain changes nothing.
 */
final class BuiltInActionScanner
{
    /** Filament's built-in actions (short class names) that read the default authorization response */
    public const ACTIONS = [
        'CreateAction', 'EditAction', 'ViewAction', 'DeleteAction', 'ReplicateAction', 'ForceDeleteAction', 'RestoreAction',
        'DeleteBulkAction', 'ForceDeleteBulkAction', 'RestoreBulkAction',
        'AttachAction', 'DetachAction', 'AssociateAction', 'DissociateAction', 'DetachBulkAction', 'DissociateBulkAction',
    ];

    /** The chained methods that tie an action to a right. */
    public const TIES = ['authorize', 'authorizeAny', 'visible', 'hidden'];

    /** @return list<array{line: int, action: string, chain: list<string>, tied: bool}> */
    public static function scan(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $hits = [];

        foreach ($tokens as $i => $token) {
            if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }

            $name = ($position = strrpos($token[1], '\\')) === false ? $token[1] : substr($token[1], $position + 1);

            if (! in_array($name, self::ACTIONS, true) || ! self::isText($tokens[$i + 1] ?? null, '::') || ! self::isString($tokens[$i + 2] ?? null, 'make') || ! self::isText($tokens[$i + 3] ?? null, '(')) {
                continue;
            }

            $next = self::afterBrackets($tokens, $i + 3);
            $chain = [];

            while (isset($tokens[$next], $tokens[$next + 1]) && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true) && is_array($tokens[$next + 1]) && $tokens[$next + 1][0] === T_STRING) {
                $chain[] = $tokens[$next + 1][1];
                $next = self::isText($tokens[$next + 2] ?? null, '(') ? self::afterBrackets($tokens, $next + 2) : $next + 2;
            }

            $hits[] = ['line' => $token[2], 'action' => $name, 'chain' => $chain, 'tied' => array_intersect(self::TIES, $chain) !== []];
        }

        return $hits;
    }

    private static function isText(mixed $token, string $text): bool
    {
        return $token === $text || (is_array($token) && $token[1] === $text);
    }

    private static function isString(mixed $token, string $text): bool
    {
        return is_array($token) && $token[0] === T_STRING && $token[1] === $text;
    }

    /** the index of the token after the bracket that closes the one at $open */
    private static function afterBrackets(array $tokens, int $open): int
    {
        $depth = 0;

        for ($i = $open; $i < count($tokens); $i++) {
            $text = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];

            if (in_array($text, ['(', '[', '{'], true) || (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;

                if ($depth === 0) {
                    return $i + 1;
                }
            }
        }

        return count($tokens);
    }
}
