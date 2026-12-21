<?php

namespace Tests\Unit\Architecture;

use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * VAL-4d.1: OrderRepository::save() rewrites every mapped column from the aggregate it is given — the tracking number and the manual-price mark
 * included (since VAL-4d). An aggregate loaded WITHOUT the row lock, saved later, would write back a stale value over what another request
 * recorded in between. So every caller that saves an EXISTING order loads it with findByIdForUpdate, inside the transaction that saves it
 * (the repository's own docblock says the same). TrackingSurvivesOrderSavesTest proves it at run time on the real paths; this pins the list.
 *
 * Read off the source with PHP's tokenizer, in app/ and packages/EasyCo/* /src: every `->save(` on an OrderRepository (a `OrderRepository $x`
 * parameter or property, or `app(OrderRepository::class)->`). The full list is pinned, with its kind:
 *  - 'locked': the file loads under the lock (findByIdForUpdate) at least once per save site, and opens a transaction itself;
 *  - 'insert': the order is a NEW aggregate (Order::create, no id): an INSERT, nothing was loaded, nothing can be stale.
 * A new caller, a new save in a pinned file without a locked load beside it, or a lost transaction fails here, and the new site is looked at.
 */
class OrderSaveCallersTest extends TestCase
{
    /** file => [kind, number of save sites, how it is safe] */
    private const KNOWN_CALLERS = [
        'app/Privacy/OrderAnonymiser.php' => ['locked', 1, 'anonymise(): DB::transaction, findByIdForUpdate, anonymise, save'],
        'app/Services/CheckoutOrchestrator.php' => ['insert', 1, 'Order::create() in the placement transaction: a new row, nothing loaded (a replay returns the existing order and never reaches the save)'],
        'app/Services/DeliveryChange/OrderDeliveryChanger.php' => ['locked', 1, 'change(): the pre-read (findById) only plans; apply() runs inside DB::transaction and re-reads with findByIdForUpdate before it saves'],
        'app/Services/GuestOrderAttacher.php' => ['locked', 1, 'claimInOpenTransaction(): called only inside DB::transaction, findByIdForUpdate, attachToAccount, save'],
        'app/Services/OrderEditor.php' => ['locked', 1, 'apply(): DB::transaction around applyWithinTransaction(), whose first read is findByIdForUpdate'],
        'app/Services/OrderStatusChanger.php' => ['locked', 2, 'performTransition() and performReturnLocked(): each inside DB::transaction, each loads with findByIdForUpdate first'],
        'app/Services/OrderTrackingRecorder.php' => ['locked', 1, 'record(): DB::transaction, findByIdForUpdate, recordTracking, save'],
    ];

    public function test_the_order_save_callers_are_the_known_ones_and_each_one_locks(): void
    {
        $found = $this->callers();
        $this->assertArrayHasKey('app/Services/OrderStatusChanger.php', $found, 'the scan found no OrderStatusChanger save at all: the scanner is broken');

        $known = array_map(static fn (array $entry): int => $entry[1], self::KNOWN_CALLERS);
        ksort($known);

        $this->assertSame($known, array_map(static fn (array $entry): int => $entry['saves'], $found), 'an OrderRepository::save() caller was added, removed or duplicated: load the order with findByIdForUpdate inside the transaction that saves it (the save writes every column from what was loaded), then classify the site in KNOWN_CALLERS');

        foreach (self::KNOWN_CALLERS as $file => [$kind, $saves, $how]) {
            $this->assertNotSame('', $how, $file.': say how it is safe');
            $site = $found[$file];

            if ($kind === 'insert') {
                $this->assertTrue($site['creates'], $file.' is pinned as an INSERT but no longer builds the order with Order::create()');

                continue;
            }

            $this->assertGreaterThanOrEqual($saves, $site['lockedLoads'], $file.': fewer findByIdForUpdate() loads than saves: a save may be working on an order loaded without the lock');
            $this->assertTrue($site['transaction'], $file.': a locked load is only a lock inside an open transaction, and this file opens none');
        }
    }

    /** The scanner itself, on a sample. */
    public function test_the_scanner_finds_each_kind_of_save_and_load(): void
    {
        $sample = <<<'PHP'
            <?php
            use EasyCo\Order\Contracts\OrderRepository;
            use EasyCo\Order\Order;
            class Sample {
                public function __construct(private readonly OrderRepository $orders, private readonly PaymentRepository $payments) {}
                public function a(): void { DB::transaction(function () { $o = $this->orders->findByIdForUpdate('1'); $this->orders->save($o); }); }
                public function b(OrderRepository $repo): void { $o = $repo->findById('1'); $repo->save($o); $this->payments->save($p); }
                public function c(): void { app(OrderRepository::class)->save(Order::create(1)); $this->orders->findById('2'); }
                public function d(): void { $this->payments->save($p); $this->carts->save($c); }
            }
            PHP;

        $this->assertSame(
            ['saves' => 3, 'lockedLoads' => 1, 'transaction' => true, 'creates' => true],
            $this->summaryOf($sample),
        );
        $this->assertNull($this->summaryOf('<?php class Other { public function __construct(private readonly PaymentRepository $payments) {} public function a() { $this->payments->save($p); } }'), 'no order repository, no site');
        $this->assertSame(
            ['saves' => 1, 'lockedLoads' => 0, 'transaction' => false, 'creates' => false],
            $this->summaryOf('<?php class New1 { public function __construct(private OrderRepository $orders) {} public function a() { $o = $this->orders->findById("1"); $this->orders->save($o); } }'),
            'a save after a plain load: no locked load, no transaction: exactly what fails the pin',
        );
    }

    // ---- the scanner ----------------------------------------------------------------------------------------------------------

    /** @return array<string, array{saves: int, lockedLoads: int, transaction: bool, creates: bool}> */
    private function callers(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        foreach (array_merge([$root.'/app'], glob($root.'/packages/EasyCo/*/src', GLOB_ONLYDIR) ?: []) as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                if (! str_contains($source, 'OrderRepository')) {
                    continue;
                }

                $summary = $this->summaryOf($source);

                if ($summary !== null) {
                    $found[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $summary;
                }
            }
        }

        ksort($found);

        return $found;
    }

    /** @return ?array{saves: int, lockedLoads: int, transaction: bool, creates: bool} null when the source never saves through an OrderRepository */
    private function summaryOf(string $source): ?array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $t): bool => ! $t->isIgnorable()));
        $repositories = $this->repositoryVariables($tokens);
        $saves = 0;
        $lockedLoads = 0;

        foreach ($tokens as $i => $token) {
            if (! $token->is(T_OBJECT_OPERATOR) || ($tokens[$i + 2]->text ?? null) !== '(') {
                continue;
            }

            $method = $tokens[$i + 1]->text;

            if (! in_array($method, ['save', 'findByIdForUpdate'], true) || ! $this->isRepositoryReceiver($tokens, $i, $repositories)) {
                continue;
            }

            $method === 'save' ? $saves++ : $lockedLoads++;
        }

        if ($saves === 0) {
            return null;
        }

        return [
            'saves' => $saves,
            'lockedLoads' => $lockedLoads,
            'transaction' => (bool) preg_match('/DB::(transaction|beginTransaction)\s*\(/', $source),
            'creates' => (bool) preg_match('/\bOrder::create\s*\(/', $source),
        ];
    }

    /** @param list<PhpToken> $tokens @return array<string, true> `$x` / `$this->x` typed OrderRepository */
    private function repositoryVariables(array $tokens): array
    {
        $vars = [];

        foreach ($tokens as $i => $token) {
            if ($token->is(T_VARIABLE) && ($tokens[$i - 1] ?? null)?->text !== null && $this->shortName($tokens[$i - 1]->text) === 'OrderRepository') {
                $vars[$token->text] = true;
                $vars['$this->'.substr($token->text, 1)] = true;
            }
        }

        return $vars;
    }

    /** @param list<PhpToken> $tokens @param array<string, true> $repositories */
    private function isRepositoryReceiver(array $tokens, int $arrow, array $repositories): bool
    {
        $prev = $tokens[$arrow - 1] ?? null;

        if ($prev === null) {
            return false;
        }

        // app(OrderRepository::class)->
        if ($prev->text === ')' && ($tokens[$arrow - 2]->text ?? null) === 'class' && ($tokens[$arrow - 3]->text ?? null) === '::' && ($tokens[$arrow - 6]->text ?? null) === 'app') {
            return $this->shortName($tokens[$arrow - 4]->text) === 'OrderRepository';
        }

        // $this->prop->
        if ($prev->is(T_STRING) && ($tokens[$arrow - 2] ?? null)?->is(T_OBJECT_OPERATOR) && ($tokens[$arrow - 3]->text ?? null) === '$this') {
            return isset($repositories['$this->'.$prev->text]);
        }

        return $prev->is(T_VARIABLE) && isset($repositories[$prev->text]);
    }

    private function shortName(string $name): string
    {
        $parts = explode('\\', $name);

        return end($parts);
    }
}
