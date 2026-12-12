<?php

namespace Tests\Feature\Concurrency;

use App\Support\Database\RepeatableRead;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InsertsCustomerOrders;
use Tests\Concerns\RacesTwoSessions;
use Tests\TestCase;

/**
 * SEC-5b: App\Support\Database\RepeatableRead gives ONE transaction REPEATABLE READ (for the transactions that rely on its gap locks:
 * CatalogDeletion, OrderBlockService::block) while the session itself stays at READ COMMITTED. Shown by behaviour, with a row another
 * session commits in the middle: REPEATABLE READ keeps the transaction's first snapshot, READ COMMITTED sees the new row.
 */
class RepeatableReadTransactionTest extends TestCase
{
    use InsertsCustomerOrders;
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

    /** @return array{0: int, 1: int} the account count before and after another session commits one more, both read inside $transaction */
    private function countsAcrossACommit(callable $transaction): array
    {
        return $transaction(function (): array {
            $before = DB::table('accounts')->count();
            $this->committedOnB(fn () => $this->insertAccount('other-'.bin2hex(random_bytes(4)).'@example.com'));

            return [$before, DB::table('accounts')->count()];
        });
    }

    public function test_its_transaction_keeps_one_snapshot_and_the_session_returns_to_read_committed(): void
    {
        [$before, $after] = $this->countsAcrossACommit(static fn (callable $work): array => RepeatableRead::transaction($work));
        $this->assertSame($before, $after, 'REPEATABLE READ: the row committed meanwhile is not in this transaction\'s snapshot');

        [$before, $after] = $this->countsAcrossACommit(static fn (callable $work): array => DB::transaction($work));
        $this->assertSame($before + 1, $after, 'the next ordinary transaction is READ COMMITTED again: it sees the new row');

        $this->assertSame('READ-COMMITTED', $this->isolationOfA());
    }

    public function test_inside_an_open_transaction_it_joins_it_as_it_is(): void
    {
        DB::beginTransaction();

        try {
            $this->assertSame(['x'], RepeatableRead::transaction(static fn (): array => ['x']), 'no SET TRANSACTION inside a transaction (MySQL refuses it): the work just runs');
        } finally {
            DB::rollBack();
        }
    }
}
