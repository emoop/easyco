<?php

namespace Tests\Feature\Concurrency;

use App\Services\CatalogDeletion;
use App\Services\VariationAxisRestructure;
use EasyCo\Catalog\AttributeDefinition;
use EasyCo\Catalog\AttributeValue;
use EasyCo\Catalog\Contracts\AttributeDefinitionRepository;
use EasyCo\Catalog\Contracts\AttributeValueRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Enums\AttributeType;
use EasyCo\Catalog\Persistence\Eloquent\VariationModel;
use EasyCo\Catalog\Product;
use EasyCo\Catalog\VariationAxis;
use EasyCo\OperationalSales\Enums\Channel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RacesTwoSessions;
use Tests\TestCase;

/**
 * SEC-5b.1: CatalogDeletion::deleteVariation() relies on REPEATABLE READ's GAP locks (catalog-domain-design.md §3.19.5): its locking
 * history read must also stop a NEW sale line for the variation from being inserted until the deletion ends. A transaction's level is
 * fixed when it starts, so when the deletion is reached INSIDE VariationAxisRestructure::apply(), it is apply()'s own transaction that
 * must be REPEATABLE READ (RepeatableRead::transaction()).
 *
 * Read from inside the deletion's transaction (a query listener that fires right after its locking history read): the level InnoDB
 * reports for this very transaction, and whether the second session can insert a sale line for the variation (innodb_lock_wait_timeout
 * 1 second: 1205 = blocked). The control shows what a plain outer transaction at the session's READ COMMITTED would do: no gap lock.
 */
class RestructureDeletionGapLockTest extends TestCase
{
    use RacesTwoSessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRace();
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();
        parent::tearDown();
        $this->assertRaceLeftDatabaseClean();
    }

    /** @return array{product: Product, variationId: string, newAxes: list<VariationAxis>} a colour × size product with one variation, and the axes that drop size */
    private function productWhoseOnlyVariationTheNewAxesDelete(): array
    {
        $color = new AttributeDefinition(id: null, code: 'color', name: 'Color', type: AttributeType::SELECT);
        app(AttributeDefinitionRepository::class)->save($color);
        $black = new AttributeValue(id: null, attributeDefinitionId: $color->id(), value: 'Black');
        $white = new AttributeValue(id: null, attributeDefinitionId: $color->id(), value: 'White');
        app(AttributeValueRepository::class)->save($black);
        app(AttributeValueRepository::class)->save($white);

        $size = new AttributeDefinition(id: null, code: 'size', name: 'Size', type: AttributeType::SELECT);
        app(AttributeDefinitionRepository::class)->save($size);
        $small = new AttributeValue(id: null, attributeDefinitionId: $size->id(), value: 'S');
        app(AttributeValueRepository::class)->save($small);

        $product = Product::createVariable('Gap Lock Shirt', 'SKU-GAP', 'gap-lock-shirt', createdAt: now()->toDateTimeImmutable());
        $product->declareVariationAxes([new VariationAxis($color, [$black, $white]), new VariationAxis($size, [$small])]);
        $product->addStandardVariation([$color->id() => $black->id(), $size->id() => $small->id()], 'SKU-GAP-1');
        app(ProductRepository::class)->save($product);

        $variationId = (string) VariationModel::query()->where('sku', 'SKU-GAP-1')->value('id');

        return ['product' => $product, 'variationId' => $variationId, 'newAxes' => [new VariationAxis($color, [$black, $white])]];
    }

    /** A committed client + transaction on session B, so B's probe INSERT of a sale line needs nothing else. */
    private function saleLineParentsOnB(): array
    {
        $b = DB::connection($this->otherSession);
        $client = $b->table('operational_sales_clients')->insertGetId(['name' => 'Race Client', 'created_at' => now(), 'updated_at' => now()]);
        $transaction = $b->table('operational_sales_transactions')->insertGetId(['channel' => Channel::POS->value, 'created_at' => now(), 'updated_at' => now()]);

        return [(int) $client, (int) $transaction];
    }

    /** B tries to insert a sale line for $variationId; true when it had to wait for a lock (1205 after 1 second). */
    private function saleLineInsertIsBlocked(string $variationId, array $parents): bool
    {
        $b = DB::connection($this->otherSession);
        $b->statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $b->table('operational_sales_sale_lines')->insert([
                'transaction_id' => $parents[1], 'client_id' => $parents[0], 'priceable_id' => $variationId, 'type' => 'sale', 'status' => 'completed',
                'quantity' => 1, 'amount_minor' => 2500, 'amount_currency' => 'EUR', 'profit_minor' => 400, 'profit_currency' => 'EUR',
                'recorded_at' => '2026-12-12 10:00:00', 'effective_at' => '2026-12-12 10:00:00', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return false;
        } catch (QueryException $e) {
            $this->assertSame(1205, (int) ($e->errorInfo[1] ?? 0), 'only a lock wait timeout means «blocked»: '.$e->getMessage());

            return true;
        }
    }

    /**
     * Runs $operation; right after the deletion's locking history read for $variationId, inside its transaction, records the level
     * InnoDB reports for that transaction and whether B's insert is blocked.
     *
     * @return array{level: ?string, blocked: ?bool}
     */
    private function probeInsideTheDeletion(string $variationId, array $parents, callable $operation): array
    {
        $probe = ['level' => null, 'blocked' => null];
        $probing = false;

        DB::listen(function (QueryExecuted $query) use (&$probe, &$probing, $variationId, $parents): void {
            if ($probing || $probe['level'] !== null || $query->connectionName !== DB::getDefaultConnection()
                || ! str_contains($query->sql, 'operational_sales_sale_lines') || ! str_ends_with(strtolower($query->sql), 'for update')) {
                return;
            }

            $probing = true;
            $probe['level'] = (string) DB::selectOne('SELECT trx_isolation_level AS level FROM information_schema.innodb_trx WHERE trx_mysql_thread_id = CONNECTION_ID()')?->level;
            $probe['blocked'] = $this->saleLineInsertIsBlocked($variationId, $parents);
            $probing = false;
        });

        $operation();

        return $probe;
    }

    public function test_the_deletion_reached_through_apply_runs_at_repeatable_read_and_blocks_a_new_sale_line_until_it_ends(): void
    {
        ['product' => $product, 'variationId' => $variationId, 'newAxes' => $newAxes] = $this->productWhoseOnlyVariationTheNewAxesDelete();
        $restructure = app(VariationAxisRestructure::class);
        $fingerprint = $restructure->impact((string) $product->id(), $newAxes, true)->fingerprint;
        $parents = $this->saleLineParentsOnB();

        $probe = $this->probeInsideTheDeletion($variationId, $parents, function () use ($restructure, $product, $newAxes, $fingerprint): void {
            $result = $restructure->apply((string) $product->id(), $newAxes, true, $fingerprint);
            $this->assertSame(1, $result->deletedVariationCount);
        });

        $this->assertSame('REPEATABLE READ', $probe['level'], 'the transaction the deletion runs in, as InnoDB reports it');
        $this->assertTrue($probe['blocked'], 'a new sale line for the variation being deleted waits for the deletion (the gap lock)');
        $this->assertSame(0, VariationModel::withTrashed()->whereKey($variationId)->count(), 'the variation was deleted (its SKU is free and the regenerated combination may take it), with no sale line');
        $this->assertSame(0, DB::table('operational_sales_sale_lines')->where('priceable_id', $variationId)->count());

        // once the restructure has ended, nothing holds the range any more
        $this->assertFalse($this->saleLineInsertIsBlocked($variationId, $parents), 'the lock ends with the transaction');
        $this->assertSame('READ-COMMITTED', $this->isolationOfA(), 'the session is back at READ COMMITTED');
    }

    /** The control: the same deletion inside a PLAIN outer transaction joins it at READ COMMITTED — no gap lock, the insert goes through. */
    public function test_control_a_plain_outer_transaction_would_run_it_at_read_committed_without_the_gap_lock(): void
    {
        ['variationId' => $variationId] = $this->productWhoseOnlyVariationTheNewAxesDelete();
        $parents = $this->saleLineParentsOnB();

        $probe = $this->probeInsideTheDeletion($variationId, $parents, function () use ($variationId): void {
            DB::transaction(fn () => app(CatalogDeletion::class)->deleteVariation($variationId));
        });

        $this->assertSame('READ COMMITTED', $probe['level']);
        $this->assertFalse($probe['blocked'], 'at READ COMMITTED the locking read takes no gap lock: the sale line is inserted');
        $this->assertSame(1, DB::table('operational_sales_sale_lines')->where('priceable_id', $variationId)->count(), 'a sale line now points at a deleted variation — what the rule is there to prevent');
    }
}
