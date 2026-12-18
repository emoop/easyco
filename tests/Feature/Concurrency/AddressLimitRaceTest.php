<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RacesTwoSessions;
use Tests\Feature\Account\Concerns\DrivesAccountApi;
use Tests\TestCase;

/**
 * SEC-5e: the limit of saved addresses per account (POST /api/addresses) is checked and written in ONE transaction, under a lock on
 * the account's row. Two real sessions (see RacesTwoSessions), deterministic:
 *
 *  - the account has 19 saved street addresses, committed;
 *  - session A adds the 20th through the real endpoint and does NOT commit yet: it holds the account's lock;
 *  - session B, through the same endpoint, stops at that lock and writes nothing (InnoDB lock wait timeout, 1 second, error 1205);
 *  - A commits; B's request, made again, counts 20 and is refused with `address_limit`.
 *
 * Without the lock B would count 19 (A's row is uncommitted) and save a 21st address.
 *
 * MySQL / MariaDB only (RacesTwoSessions skips elsewhere, by name).
 */
class AddressLimitRaceTest extends TestCase
{
    use DrivesAccountApi;
    use RacesTwoSessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRace();
        $this->driveAccountApi();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();
        parent::tearDown();
        $this->assertRaceLeftDatabaseClean();
    }

    /** @return array<string, string> */
    private function payload(): array
    {
        return [
            'delivery_type' => 'street_address',
            'recipient_first_name' => 'Ivan', 'recipient_last_name' => 'Ivanov',
            'phone' => '+359888123456',
            'country' => 'BG', 'city' => 'Sofia', 'postal_code' => '1000', 'address_line_1' => 'Vitosha Blvd 1',
        ];
    }

    private function savedCount(int $accountId): int
    {
        return (int) DB::table('addresses')->where('account_id', $accountId)->count();
    }

    public function test_two_requests_of_one_account_at_the_limit_save_exactly_one_more_address(): void
    {
        $account = $this->verifiedAccount('racer@example.com');
        $accountId = (int) $account->getKey();

        for ($i = 1; $i <= 19; $i++) {
            DB::table('addresses')->insert([
                'account_id' => $accountId, 'delivery_type' => 'street_address', 'recipient_first_name' => 'Ivan', 'recipient_last_name' => 'Ivanov',
                'phone' => '+359888123456', 'country' => 'BG', 'city' => 'Sofia', 'postal_code' => '1000', 'address_line_1' => "Street {$i}",
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // A: the 20th address, inside a transaction that stays open
        DB::beginTransaction();
        $this->actingAs($account, 'customer')->postJson('/api/addresses', $this->payload())->assertCreated();
        DB::connection($this->otherSession)->statement('SET SESSION innodb_lock_wait_timeout = 1');

        // B: stops at the account's lock, nothing written
        DB::connection($this->otherSession)->enableQueryLog();

        try {
            $this->withoutExceptionHandling();
            $this->committedOnB(fn () => $this->actingAs($account, 'customer')->postJson('/api/addresses', $this->payload()));
            $this->fail('the second request went past the lock on the account.');
        } catch (QueryException|\Illuminate\Database\DeadlockException $exception) {
            $this->assertStringContainsString('1205 Lock wait timeout', $exception->getMessage(), 'B was waiting on A\'s lock');
        }

        // What B did before it stopped: nothing that reads the addresses. The lock on the account's row is its first statement and is the one
        // that waited (a statement that times out is not logged); the old order, count then write, logged the count of the addresses (19) first and
        // stopped later, on a foreign-key lock.
        $statements = array_map(static fn (array $q): string => strtolower($q['query']), DB::connection($this->otherSession)->getQueryLog());
        $reads = array_values(array_filter($statements, static fn (string $q): bool => str_contains($q, 'from `addresses`')));
        $this->assertSame([], $reads, 'B read no address before it held the lock on the account');

        $this->withExceptionHandling();
        DB::commit();
        $this->assertSame(20, $this->savedCount($accountId), 'A\'s address is the 20th and B wrote nothing');

        // B again: it counts A's address and is refused
        $this->committedOnB(fn () => $this->actingAs($account, 'customer')->postJson('/api/addresses', $this->payload())->assertStatus(422)->assertJsonValidationErrors(['address_limit']));
        $this->assertSame(20, $this->savedCount($accountId));
    }
}
