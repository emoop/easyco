<?php

namespace Tests\Unit\Architecture;

use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * SEC-5b.1: a transaction's isolation level is fixed when it STARTS. App\Support\Database\RepeatableRead asks for REPEATABLE READ
 * (for its gap locks) only when it opens the transaction itself; called inside a transaction somebody else opened, it joins that one
 * at the session's READ COMMITTED and the gap locks are gone. So every call of a method that needs them must be either TOP-LEVEL (no
 * transaction around it in its method) or inside RepeatableRead::transaction(). A plain DB::transaction() / ->transaction() /
 * beginTransaction() around one fails here.
 *
 * Read off the source with PHP's own tokenizer: every `->method(` in app/ and packages/EasyCo/* /src whose receiver is, by the
 * file's own text, an instance of the class (`app(Class::class)->`, a `$var = app(Class::class)`, a `Class $var` parameter or a
 * `Class $prop` property). VariationAxisRestructure::apply() is in the list because it reaches CatalogDeletion::deleteVariation()
 * inside its own RepeatableRead transaction — wrapped in a plain transaction, it would lose the level the same way. The full list
 * of call sites is pinned too, so a new one is looked at (and classified here) rather than slipping by.
 */
class RepeatableReadCallersTest extends TestCase
{
    /** class short name => methods that must run in a transaction RepeatableRead opened */
    private const TARGETS = [
        'CatalogDeletion' => ['deleteVariation', 'deleteProduct'],
        'OrderBlockService' => ['block'],
        'VariationAxisRestructure' => ['apply'],
    ];

    /** file => list of "Class::method" call sites, as found today */
    private const KNOWN_CALL_SITES = [
        'app/Filament/Pages/CustomerPage.php' => ['OrderBlockService::block'],
        'app/Filament/Resources/OrderBlockResource.php' => ['OrderBlockService::block'],
        'app/Filament/Resources/ProductResource.php' => ['CatalogDeletion::deleteProduct', 'CatalogDeletion::deleteProduct'],
        'app/Filament/Resources/ProductResource/Pages/EditVariableProduct.php' => ['VariationAxisRestructure::apply', 'CatalogDeletion::deleteVariation'],
        'app/Filament/Support/OrderBlockActions.php' => ['OrderBlockService::block'],
        'app/Services/VariationAxisRestructure.php' => ['CatalogDeletion::deleteVariation'],
    ];

    public function test_every_call_site_is_top_level_or_inside_repeatable_read_transaction(): void
    {
        $sites = $this->callSites();
        $this->assertNotEmpty($sites, 'the scan found no call site at all: the scanner is broken');

        $wrong = [];

        foreach ($sites as $site) {
            if ($site['enclosing'] !== null && $site['enclosing'] !== 'RepeatableRead::transaction') {
                $wrong[] = "{$site['file']}:{$site['line']} {$site['call']} runs inside {$site['enclosing']}";
            }
        }

        $this->assertSame([], $wrong, 'these calls would join a READ COMMITTED transaction and lose the gap locks: wrap the OUTER transaction in RepeatableRead::transaction()');
    }

    public function test_the_call_sites_are_the_known_ones(): void
    {
        $found = [];

        foreach ($this->callSites() as $site) {
            $found[$site['file']][] = $site['call'];
        }

        ksort($found);
        $known = self::KNOWN_CALL_SITES;
        ksort($known);

        $this->assertSame($known, $found, 'a call site was added or removed: check it against the rule above, then update KNOWN_CALL_SITES');
    }

    public function test_the_three_methods_and_apply_open_their_transaction_through_repeatable_read(): void
    {
        $root = dirname(__DIR__, 3);

        foreach ([
            'app/Services/CatalogDeletion.php' => 2,
            'app/Services/OrderBlockService.php' => 1,
            'app/Services/VariationAxisRestructure.php' => 1,
        ] as $file => $count) {
            $source = (string) file_get_contents($root.'/'.$file);
            $this->assertSame($count, substr_count($source, 'RepeatableRead::transaction('), $file);
            $this->assertSame(0, preg_match_all('/DB::transaction\(|->beginTransaction\(/', $source), $file.' must not open a plain transaction');
        }
    }

    /** The scanner itself, on a sample: a plain transaction around a call is reported, RepeatableRead and top level are not. */
    public function test_the_scanner_sees_an_enclosing_transaction(): void
    {
        $sample = <<<'PHP'
            <?php
            class Sample {
                public function __construct(private readonly CatalogDeletion $deletion) {}
                public function a(): void { DB::transaction(function () { $this->deletion->deleteVariation('1'); }); }
                public function b(): void { RepeatableRead::transaction(fn () => app(CatalogDeletion::class)->deleteProduct('1')); }
                public function c(): void { $d = app(CatalogDeletion::class); $d->deleteProduct('1'); }
                public function d(): void { DB::connection()->transaction(fn () => app(OrderBlockService::class)->block()); }
                public function e(): void { $this->products->deleteVariation('1'); Cache::lock('x')->block(5, fn () => 1); }
            }
            PHP;

        $sites = array_map(static fn (array $s): string => $s['call'].' @ '.($s['enclosing'] ?? 'top'), $this->sitesIn(PhpToken::tokenize($sample), 'sample.php'));

        $this->assertSame([
            'CatalogDeletion::deleteVariation @ DB::transaction',
            'CatalogDeletion::deleteProduct @ RepeatableRead::transaction',
            'CatalogDeletion::deleteProduct @ top',
            'OrderBlockService::block @ ->transaction',
        ], $sites);
    }

    // ---- the scanner ----------------------------------------------------------------------------------------------------------

    /** @return list<array{file: string, line: int, call: string, enclosing: ?string}> */
    private function callSites(): array
    {
        $root = dirname(__DIR__, 3);
        $sites = [];

        foreach (array_merge([$root.'/app'], glob($root.'/packages/EasyCo/*/src', GLOB_ONLYDIR) ?: []) as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                if (! preg_match('/\b(CatalogDeletion|OrderBlockService|VariationAxisRestructure)\b/', $source)) {
                    continue;
                }

                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                array_push($sites, ...$this->sitesIn(PhpToken::tokenize($source), $relative));
            }
        }

        usort($sites, static fn (array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

        return $sites;
    }

    /**
     * @param  list<PhpToken>  $all
     * @return list<array{file: string, line: int, call: string, enclosing: ?string}>
     */
    private function sitesIn(array $all, string $file): array
    {
        $tokens = array_values(array_filter($all, static fn (PhpToken $t): bool => ! $t->isIgnorable()));
        $typed = $this->typedVariables($tokens);
        $sites = [];

        foreach ($tokens as $i => $token) {
            if (! $token->is(T_OBJECT_OPERATOR) || ! isset($tokens[$i + 2]) || $tokens[$i + 2]->text !== '(') {
                continue;
            }

            $method = $tokens[$i + 1]->text;
            $class = $this->receiverClass($tokens, $i, $typed);

            if ($class === null || ! in_array($method, self::TARGETS[$class] ?? [], true)) {
                continue;
            }

            $sites[] = ['file' => $file, 'line' => $token->line, 'call' => $class.'::'.$method, 'enclosing' => $this->enclosingTransaction($tokens, $i)];
        }

        return $sites;
    }

    /**
     * `$name` / `$this->name` => class, from `Class $name` (a parameter or a promoted / typed property) and `$name = app(Class::class)`.
     *
     * @param  list<PhpToken>  $tokens
     * @return array<string, string>
     */
    private function typedVariables(array $tokens): array
    {
        $typed = [];

        foreach ($tokens as $i => $token) {
            if (! $token->is(T_VARIABLE)) {
                continue;
            }

            $before = $tokens[$i - 1] ?? null;

            if ($before !== null && isset(self::TARGETS[$this->shortName($before->text)])) {
                $typed[$token->text] = $this->shortName($before->text);
                $typed['$this->'.substr($token->text, 1)] = $this->shortName($before->text);
            }

            if (($tokens[$i + 1]->text ?? null) === '=' && ($class = $this->appOf($tokens, $i + 2)) !== null) {
                $typed[$token->text] = $class;
            }
        }

        return $typed;
    }

    /** @param list<PhpToken> $tokens  the class of `app(Class::class)` starting at $at, or null */
    private function appOf(array $tokens, int $at): ?string
    {
        if (($tokens[$at]->text ?? null) !== 'app' || ($tokens[$at + 1]->text ?? null) !== '(' || ($tokens[$at + 3]->text ?? null) !== '::' || ($tokens[$at + 4]->text ?? null) !== 'class') {
            return null;
        }

        $class = $this->shortName($tokens[$at + 2]->text);

        return isset(self::TARGETS[$class]) ? $class : null;
    }

    /** @param list<PhpToken> $tokens  the receiver of the `->` at $arrow, when it is one of the target classes */
    private function receiverClass(array $tokens, int $arrow, array $typed): ?string
    {
        $prev = $tokens[$arrow - 1] ?? null;

        if ($prev === null) {
            return null;
        }

        // app(Class::class)->
        if ($prev->text === ')' && ($tokens[$arrow - 2]->text ?? null) === 'class' && ($tokens[$arrow - 3]->text ?? null) === '::' && ($tokens[$arrow - 5]->text ?? null) === '(' && ($tokens[$arrow - 6]->text ?? null) === 'app') {
            $class = $this->shortName($tokens[$arrow - 4]->text);

            return isset(self::TARGETS[$class]) ? $class : null;
        }

        // $this->prop->
        if ($prev->is(T_STRING) && ($tokens[$arrow - 2] ?? null)?->is(T_OBJECT_OPERATOR) && ($tokens[$arrow - 3]->text ?? null) === '$this') {
            return $typed['$this->'.$prev->text] ?? null;
        }

        // $var->
        if ($prev->is(T_VARIABLE)) {
            return $typed[$prev->text] ?? null;
        }

        return null;
    }

    /**
     * The innermost enclosing transaction call: walking back from the call, an opening `(` that is not closed before it encloses the
     * call; `transaction(` preceded by `RepeatableRead::`, `DB::` or `->` names it. `beginTransaction(` anywhere earlier in the same
     * function counts too. Null = top-level.
     *
     * @param  list<PhpToken>  $tokens
     */
    private function enclosingTransaction(array $tokens, int $at): ?string
    {
        $depth = 0;

        for ($i = $at - 1; $i >= 0; $i--) {
            $text = $tokens[$i]->text;

            if ($text === ')') {
                $depth++;
            } elseif ($text === '(') {
                if ($depth > 0) {
                    $depth--;

                    continue;
                }

                $name = $tokens[$i - 1]->text ?? '';
                $glue = $tokens[$i - 2]->text ?? '';

                if ($name === 'transaction') {
                    return $glue === '::' ? $this->shortName($tokens[$i - 3]->text ?? '').'::transaction' : '->transaction';
                }
            } elseif ($tokens[$i]->is(T_FUNCTION) && $depth === 0 && ($tokens[$i - 1] ?? null)?->is([T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT])) {
                // the start of the enclosing METHOD: a beginTransaction() between it and the call is a transaction around it
                foreach (array_slice($tokens, $i, $at - $i) as $inner) {
                    if ($inner->text === 'beginTransaction') {
                        return '->beginTransaction';
                    }
                }

                return null;
            }
        }

        return null;
    }

    private function shortName(string $name): string
    {
        $parts = explode('\\', ltrim($name, '\\'));

        return end($parts);
    }
}
