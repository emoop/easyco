<?php

namespace Tests\Unit\Architecture;

use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * VAL-1 (VAL-0 #2): a stock quantity is SET in one place only, App\Services\StockAdjuster — its compare-and-swap for a form or client that
 * read the quantity earlier, its absolute set for a source of truth. The atomic deltas (StockLevelRepository::increase()/decrease()) stay
 * callable from anywhere: they are single conditional statements, nothing stale can be written through them.
 *
 * Read off the source with PHP's tokenizer, in app/ and packages/EasyCo/* /src:
 *  - `->save(` / `->setIfQuantityIs(` on a StockLevelRepository (a `StockLevelRepository $x` parameter or property, or
 *    `app(StockLevelRepository::class)->`);
 *  - `->setQuantity(` in a file that uses EasyCo\Inventory (the StockLevel entity; Cart's own CartLine::setQuantity() is not stock);
 *  - any write on the table itself: `StockLevelModel::` or `DB::table('stock_levels')` followed, in the same statement, by
 *    update / insert / upsert / create / increment / decrement / delete and their variants, and raw SQL that writes stock_levels.
 * The full list is pinned, so a new site is looked at (and classified here) rather than slipping by.
 */
class StockWriteCallersTest extends TestCase
{
    private const WRITE_METHODS = [
        'update', 'updateOrCreate', 'updateOrInsert', 'upsert', 'insert', 'insertOrIgnore', 'insertGetId', 'create', 'forceCreate',
        'firstOrCreate', 'increment', 'decrement', 'incrementEach', 'decrementEach', 'delete', 'forceDelete', 'truncate', 'save',
    ];

    /** file => sorted list of the stock write sites found there today */
    private const KNOWN_SITES = [
        // THE place a quantity is set
        'app/Services/StockAdjuster.php' => ['StockLevel::setQuantity', 'StockLevelRepository::save', 'StockLevelRepository::setIfQuantityIs'],
        // the app-layer decorator of the repository: delegates to the real one (P6a)
        'app/Services/PriceSort/StockRefreshingRepository.php' => ['StockLevelRepository::save', 'StockLevelRepository::setIfQuantityIs'],
        // the repository itself: its upsert, its compare-and-swap, its atomic deltas
        'packages/EasyCo/Inventory/src/Persistence/Eloquent/EloquentStockLevelRepository.php' => [
            'StockLevelModel::decrement', 'StockLevelModel::firstOrCreate', 'StockLevelModel::increment', 'StockLevelModel::insertOrIgnore',
            'StockLevelModel::update', 'StockLevelModel::updateOrCreate',
        ],
        // the row goes with its variation (a permanent deletion; a dev-only prune command)
        'app/Services/CatalogDeletion.php' => ['stock_levels::delete'],
        'app/Console/Commands/PruneProductsToOriginal.php' => ['StockLevelModel::delete'],
    ];

    public function test_the_stock_write_sites_are_the_known_ones(): void
    {
        $found = $this->sites();
        $this->assertArrayHasKey('app/Services/StockAdjuster.php', $found, 'the scan found no StockAdjuster write at all: the scanner is broken');

        $known = self::KNOWN_SITES;
        ksort($known);

        $this->assertSame($known, $found, 'a stock write was added or removed outside StockAdjuster: a stock quantity is set through StockAdjuster (setIfUnchanged() for a form or a client that read it, set() for a source of truth); the atomic increase()/decrease() are free to use. Classify the new site, then update KNOWN_SITES');
    }

    /** The scanner itself, on a sample. */
    public function test_the_scanner_finds_each_kind_of_write(): void
    {
        $sample = <<<'PHP'
            <?php
            use EasyCo\Inventory\StockLevel;
            class Sample {
                public function __construct(private readonly StockLevelRepository $stockLevels, private CartRepository $carts) {}
                public function a(StockLevel $level): void { $level->setQuantity(3); $this->stockLevels->save($level); }
                public function b(): void { app(StockLevelRepository::class)->setIfQuantityIs('1', 2, 3); $this->carts->save($x); }
                public function c(): void { StockLevelModel::where('variation_id', 1)->update(['quantity' => 0]); StockLevelModel::where('x', 1)->first(); }
                public function d(): void { DB::table('stock_levels')->where('id', 1)->increment('quantity'); DB::table('stock_levels')->count(); }
                public function e(): void { $this->stockLevels->decrease('1', 2); DB::statement('UPDATE stock_levels SET quantity = 0'); }
            }
            PHP;

        $sites = $this->sitesIn($sample);
        sort($sites);

        $this->assertSame([
            'StockLevel::setQuantity',
            'StockLevelModel::update',
            'StockLevelRepository::save',
            'StockLevelRepository::setIfQuantityIs',
            'raw SQL',
            'stock_levels::increment',
        ], $sites);
    }

    // ---- the scanner ----------------------------------------------------------------------------------------------------------

    /** @return array<string, list<string>> */
    private function sites(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        foreach (array_merge([$root.'/app'], glob($root.'/packages/EasyCo/*/src', GLOB_ONLYDIR) ?: []) as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                if (! preg_match('/StockLevel|stock_levels/', $source)) {
                    continue;
                }

                $sites = $this->sitesIn($source);

                if ($sites !== []) {
                    sort($sites);
                    $found[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $sites;
                }
            }
        }

        ksort($found);

        return $found;
    }

    /** @return list<string> */
    private function sitesIn(string $source): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $t): bool => ! $t->isIgnorable()));
        $usesInventory = str_contains($source, 'EasyCo\\Inventory');
        $repositories = $this->repositoryVariables($tokens);
        $sites = [];

        foreach ($tokens as $i => $token) {
            // ->method( on a StockLevelRepository / StockLevel
            if ($token->is(T_OBJECT_OPERATOR) && ($tokens[$i + 2]->text ?? null) === '(') {
                $method = $tokens[$i + 1]->text;

                if ($method === 'setQuantity' && $usesInventory) {
                    $sites[] = 'StockLevel::setQuantity';
                } elseif (in_array($method, ['save', 'setIfQuantityIs'], true) && $this->isRepositoryReceiver($tokens, $i, $repositories)) {
                    $sites[] = 'StockLevelRepository::'.$method;
                }
            }

            // StockLevelModel::... / DB::table('stock_levels')... — a write method anywhere in the same statement
            $subject = null;

            if ($token->text === 'StockLevelModel' && ($tokens[$i + 1]->text ?? null) === '::' && ($tokens[$i + 2]->text ?? null) !== 'class') {
                $subject = 'StockLevelModel';
            } elseif ($token->text === 'table' && ($tokens[$i + 1]->text ?? null) === '(' && trim($tokens[$i + 2]->text ?? '', '\'"') === 'stock_levels') {
                $subject = 'stock_levels';
            }

            if ($subject !== null) {
                for ($j = $i + 1; isset($tokens[$j]) && $tokens[$j]->text !== ';'; $j++) {
                    if (($tokens[$j]->is(T_OBJECT_OPERATOR) || $tokens[$j]->text === '::') && in_array($tokens[$j + 1]->text ?? '', self::WRITE_METHODS, true) && ($tokens[$j + 2]->text ?? null) === '(') {
                        $sites[] = $subject.'::'.$tokens[$j + 1]->text;
                    }
                }
            }

            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/\b(UPDATE|INSERT\s+INTO|DELETE\s+FROM|REPLACE\s+INTO)\s+`?stock_levels\b/i', $token->text)) {
                $sites[] = 'raw SQL';
            }
        }

        return $sites;
    }

    /** @param list<PhpToken> $tokens @return array<string, true> `$x` / `$this->x` typed StockLevelRepository */
    private function repositoryVariables(array $tokens): array
    {
        $vars = [];

        foreach ($tokens as $i => $token) {
            if ($token->is(T_VARIABLE) && ($tokens[$i - 1] ?? null)?->text !== null && $this->shortName($tokens[$i - 1]->text) === 'StockLevelRepository') {
                $vars[$token->text] = true;
                $vars['$this->'.substr($token->text, 1)] = true;
            }
        }

        return $vars;
    }

    /** @param list<PhpToken> $tokens */
    private function isRepositoryReceiver(array $tokens, int $arrow, array $repositories): bool
    {
        $prev = $tokens[$arrow - 1] ?? null;

        if ($prev === null) {
            return false;
        }

        // app(StockLevelRepository::class)->
        if ($prev->text === ')' && ($tokens[$arrow - 2]->text ?? null) === 'class' && ($tokens[$arrow - 3]->text ?? null) === '::' && ($tokens[$arrow - 6]->text ?? null) === 'app') {
            return $this->shortName($tokens[$arrow - 4]->text) === 'StockLevelRepository';
        }

        // $this->prop->
        if ($prev->is(T_STRING) && ($tokens[$arrow - 2] ?? null)?->is(T_OBJECT_OPERATOR) && ($tokens[$arrow - 3]->text ?? null) === '$this') {
            return isset($repositories['$this->'.$prev->text]);
        }

        return $prev->is(T_VARIABLE) && isset($repositories[$prev->text]);
    }

    private function shortName(string $name): string
    {
        $parts = explode('\\', ltrim($name, '\\'));

        return end($parts);
    }
}
