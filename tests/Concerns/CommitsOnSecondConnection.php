<?php

namespace Tests\Concerns;

use EasyCo\OperationalSales\Enums\Channel;
use EasyCo\OperationalSales\Persistence\Eloquent\ClientModel;
use EasyCo\OperationalSales\Persistence\Eloquent\SaleLineModel;
use EasyCo\OperationalSales\Persistence\Eloquent\TransactionModel;
use Illuminate\Support\Facades\DB;

/**
 * Rows committed on a SECOND database connection, outside the test's own RefreshDatabase transaction. A rollback cannot
 * reach them, so each one is registered the moment it is written and deleted when the test ends, also when it ends with an
 * exception. Without that one broken test leaks its rows into every later test of the same run.
 *
 * The deletion runs as a «before application destroyed» callback: AFTER RefreshDatabase's rollback (registered in setUp),
 * so the test's locks are released, and BEFORE the framework disconnects the connections and flushes the application.
 * It must not move after parent::tearDown(): since Laravel 13.4x the connections are disconnected there, and a query then
 * has no application to reconnect with («Target class [config] does not exist»).
 */
trait CommitsOnSecondConnection
{
    /** @var list<array{string, string}> table and id, in the order they were written */
    private array $committedRows = [];

    protected function openSecondConnection(): void
    {
        config()->set(
            'database.connections.deletion_race',
            config('database.connections.'.config('database.default'))
        );
        DB::purge('deletion_race');
    }

    protected function deleteWhenTheTestEnds(string $table, int|string $id): void
    {
        if ($this->committedRows === []) {
            $this->beforeApplicationDestroyed(function (): void {
                // newest first: a sale line before the transaction and the client it points at
                foreach (array_reverse($this->committedRows) as [$table, $id]) {
                    DB::connection('deletion_race')->table($table)->where('id', $id)->delete();
                }

                $this->committedRows = [];
            });
        }

        $this->committedRows[] = [$table, (string) $id];
    }

    /**
     * Commits a sale line for $variationId on the SECOND connection — outside the test's own wrapping transaction, so its
     * write is genuinely committed and genuinely invisible to the snapshot the first connection already established.
     */
    private function commitSaleLineOnSecondConnection(string $variationId): void
    {
        $clientId = (string) ClientModel::on('deletion_race')->create(['name' => 'Race Client'])->id;
        $this->deleteWhenTheTestEnds('operational_sales_clients', $clientId);

        $transactionId = (string) TransactionModel::on('deletion_race')->create(['channel' => Channel::POS->value])->id;
        $this->deleteWhenTheTestEnds('operational_sales_transactions', $transactionId);

        $line = SaleLineModel::on('deletion_race')->create([
            'transaction_id' => $transactionId,
            'client_id' => $clientId,
            'priceable_id' => $variationId,
            'type' => 'sale',
            'status' => 'completed',
            'quantity' => 1,
            'amount_minor' => 2500,
            'amount_currency' => 'EUR',
            'profit_minor' => 400,
            'profit_currency' => 'EUR',
            'recorded_at' => '2026-08-25 10:00:00',
            'effective_at' => '2026-08-20 09:00:00',
        ]);
        $this->deleteWhenTheTestEnds('operational_sales_sale_lines', $line->id);
    }
}
