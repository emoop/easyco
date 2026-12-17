<?php

namespace App\Support\Scan;

use PhpToken;

/**
 * What the scanner learns about one source before it looks for a write: its namespace, its imports, its constants, the variables it assigns a literal string, the named function every
 * token sits in, and the variables tagged as holding a package model or a builder.
 *
 * @internal
 */
final class ScannedSource
{
    public string $namespace = '';

    /** @var array<string, string> alias => fully qualified name */
    public array $uses = [];

    /** @var list<array{line: int, name: string}> */
    public array $imports = [];

    /** @var array<int, true> indexes of the tokens a `use` statement consumes */
    public array $importTokens = [];

    /** @var array<string, string> */
    public array $constants = [];

    /** @var array<string, string> variable => the literal text assigned to it (`$sql = '…'`, `$sql .= '…'`, a heredoc) */
    public array $strings = [];

    /** @var list<array{0: int, 1: string}> the docblocks: index of the next token, text */
    public array $docs = [];

    /** @var array<int, int> token index => index of the named function that holds it (0: none) */
    public array $scopeOf = [];

    /** @var array<int, array<string, true>> scope => tagged variable keys (scope 0 is class-wide: `$this->x`) */
    public array $tags = [];

    /** @var array<string, true> the methods of this file that return a package model or a builder on a package table */
    public array $modelMethods = [];

    /** the package model the class of this file extends, if any */
    public ?string $extends = null;

    /** @param list<PhpToken> $tokens */
    public function __construct(public array $tokens, string $source)
    {
        $this->readImports();
        $this->constants = PackageSourceScanner::constants($tokens);
        $this->readScopes();
        $this->readStrings();
        $this->readDocs($source);
        $this->readExtends();
    }

    public function tag(int $at, string $key): void
    {
        $this->tags[$this->scopeOf[$at] ?? 0][$key] = true;
    }

    public function isTagged(int $at, string $key): bool
    {
        return isset($this->tags[$this->scopeOf[$at] ?? 0][$key]) || isset($this->tags[0][$key]);
    }

    private function readImports(): void
    {
        $t = $this->tokens;
        $depth = 0;

        foreach ($t as $i => $token) {
            if (in_array($token->text, ['{'], true) || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            } elseif ($token->is(T_NAMESPACE) && ($t[$i + 1] ?? null)?->is([T_STRING, T_NAME_QUALIFIED])) {
                $this->namespace = $t[$i + 1]->text;
            } elseif ($token->is(T_USE) && $depth === 0) {
                $this->readUse($i);
            }
        }
    }

    private function readUse(int $at): void
    {
        $t = $this->tokens;
        $j = $at + 1;

        if (($t[$j]->text ?? '') === '(') {
            return; // a closure's `use ($x)`
        }

        if (($t[$j] ?? null)?->is([T_FUNCTION, T_CONST])) {
            while (isset($t[$j]) && $t[$j]->text !== ';') {
                $this->importTokens[$j] = true;
                $j++;
            }

            return;
        }

        $this->importTokens[$at] = true;
        $prefix = '';

        for (; isset($t[$j]) && $t[$j]->text !== ';'; $j++) {
            $this->importTokens[$j] = true;
            $x = $t[$j];

            if ($x->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && ! ($t[$j - 1] ?? null)?->is(T_AS)) {
                $name = ltrim($x->text, '\\');
                $inGroup = $prefix !== '';
                $full = $inGroup ? $prefix.$name : $name;

                if (($t[$j + 1]->text ?? '') === '\\' && ($t[$j + 2]->text ?? '') === '{') {
                    $prefix = $full.'\\';
                    $j++;
                    $this->importTokens[$j] = true;

                    continue;
                }

                $alias = ($t[$j + 1] ?? null)?->is(T_AS) && isset($t[$j + 2]) ? $t[$j + 2]->text : null;
                $parts = explode('\\', $full);
                $this->uses[$alias ?? end($parts)] = $full;
                $this->imports[] = ['line' => $x->line, 'name' => $full];
            } elseif ($x->text === '}') {
                $prefix = '';
            }
        }
    }

    private function readScopes(): void
    {
        $t = $this->tokens;
        $this->scopeOf = array_fill(0, count($t), 0);

        foreach ($t as $i => $token) {
            if (! $token->is(T_FUNCTION)) {
                continue;
            }

            $k = $i + 1;

            if (($t[$k]->text ?? '') === '&') {
                $k++;
            }

            if (! ($t[$k] ?? null)?->is(T_STRING) || ($t[$k + 1]->text ?? '') !== '(') {
                continue;
            }

            $closeParams = $this->matchingParen($k + 1);

            for ($j = ($closeParams ?? $k) + 1; isset($t[$j]) && ! in_array($t[$j]->text, ['{', ';'], true); $j++) {
                // the return type
            }

            if (($t[$j]->text ?? '') !== '{') {
                continue;
            }

            $end = $this->matchingParen($j) ?? count($t) - 1;

            for ($x = $i; $x <= $end; $x++) {
                $this->scopeOf[$x] = $i;
            }
        }
    }

    private function matchingParen(int $open): ?int
    {
        $depth = 0;

        for ($j = $open, $n = count($this->tokens); $j < $n; $j++) {
            $x = $this->tokens[$j];

            if (in_array($x->text, ['(', '[', '{'], true) || $x->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($x->text, [')', ']', '}'], true)) {
                $depth--;

                if ($depth === 0) {
                    return $j;
                }
            }
        }

        return null;
    }

    /** `$sql = '…';` / `$sql .= "…";` / `$sql = <<<SQL … SQL;`: the text of the strings assigned to a variable (to read the SQL a call takes by variable) */
    private function readStrings(): void
    {
        $t = $this->tokens;

        foreach ($t as $i => $token) {
            if (! $token->is(T_VARIABLE) || ! (in_array($t[$i + 1]->text ?? '', ['=', '.='], true))) {
                continue;
            }

            for ($j = $i + 2; isset($t[$j]) && $t[$j]->text !== ';'; $j++) {
                if ($t[$j]->is(T_CONSTANT_ENCAPSED_STRING)) {
                    $this->strings[$token->text] = ($this->strings[$token->text] ?? '').' '.substr($t[$j]->text, 1, -1);
                } elseif ($t[$j]->is(T_ENCAPSED_AND_WHITESPACE)) {
                    $this->strings[$token->text] = ($this->strings[$token->text] ?? '').' '.$t[$j]->text;
                } elseif ($t[$j]->is(T_STRING) && ($t[$j - 1]->text ?? '') === '::' && isset($this->constants[$t[$j]->text])) {
                    $this->strings[$token->text] = ($this->strings[$token->text] ?? '').' '.$this->constants[$t[$j]->text];
                }
            }
        }
    }

    private function readDocs(string $source): void
    {
        $index = 0;

        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->is(T_DOC_COMMENT)) {
                $this->docs[] = [$index, $token->text];

                continue;
            }

            if (! $token->isIgnorable() && ! $token->is(T_INLINE_HTML)) {
                $index++;
            }
        }
    }

    private function readExtends(): void
    {
        foreach ($this->tokens as $i => $token) {
            if ($token->is(T_EXTENDS) && ($this->tokens[$i + 1] ?? null)?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $name = $this->tokens[$i + 1]->text;
                $this->extends = str_starts_with($name, '\\') ? ltrim($name, '\\') : $this->qualifyName($name);

                return;
            }
        }
    }

    /** The fully qualified name of a name as written in this file (through its `use` imports and namespace). */
    public function qualifyName(string $name): string
    {
        $first = strstr($name, '\\', true);
        $head = $first === false ? $name : $first;

        if (isset($this->uses[$head])) {
            return $this->uses[$head].($first === false ? '' : substr($name, strlen($head)));
        }

        return ($this->namespace !== '' ? $this->namespace.'\\' : '').$name;
    }
}
