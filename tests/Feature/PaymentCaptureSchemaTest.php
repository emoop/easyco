<?php

namespace Tests\Feature;

use Closure;
use EasyCo\Order\Enums\OrderStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\OpensPaymentSessions;
use Tests\Concerns\RestoresSchemaWithoutRemigrating;
use Tests\Support\FakeOnlinePayment;
use Tests\TestCase;

/**
 * PAY-3 (CLAUDE.md rule 2): what the DATABASE itself refuses about captured money and payment sessions, and that the two migrations go down
 * and up, and stop on a row that breaks a rule. DDL commits implicitly in MySQL, so tearDown puts the schema back and the fingerprint
 * trait proves the database is unchanged. The CHECKs are MySQL/MariaDB only (the suite's database).
 */
class PaymentCaptureSchemaTest extends TestCase
{
    use BuildsRefundableOrders;
    use OpensPaymentSessions;
    use RefreshDatabase;
    use RestoresSchemaWithoutRemigrating;

    private const PAYMENTS = 'packages/EasyCo/Payment/database/migrations/2026_12_30_000001_add_capture_to_payments_table.php';

    private const SESSIONS = 'packages/EasyCo/Payment/database/migrations/2026_12_30_000002_create_payment_sessions_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureDatabaseFingerprint();
        FakeOnlinePayment::install($this->app);
    }

    protected function tearDown(): void
    {
        if (! Schema::hasColumn('payments', 'captured_at')) {
            DB::table('payments')->delete();
            $this->migration(self::PAYMENTS)->up();
        }

        if (! Schema::hasTable('payment_sessions')) {
            $this->migration(self::SESSIONS)->up();
        }

        $this->restoreFingerprintedState();
        $this->databaseMatchesFingerprint();
        parent::tearDown();
        $this->skipRemigrationIfClean();
    }

    private function migration(string $path): Migration
    {
        return require base_path($path);
    }

    /** @param int $code MySQL: 1062 a unique key, 3819 a CHECK, 1451 a foreign key */
    private function assertDatabaseRefuses(int $code, Closure $write, string $case): void
    {
        try {
            $write();
            $this->fail("{$case}: the database must refuse it.");
        } catch (QueryException $e) {
            $this->assertSame($code, $e->errorInfo[1], $case);
        }
    }

    private function sessionRow(array $order, array $with = []): array
    {
        return $with + [
            'public_id' => (string) Str::ulid(), 'payment_id' => $order['payment']->id(), 'order_id' => $order['orderId'], 'method' => FakeOnlinePayment::CODE,
            'mode' => 'test', 'amount_minor' => 2000, 'amount_currency' => 'EUR', 'status' => 'expired', 'created_at' => now(),
        ];
    }

    public function test_a_captured_row_is_whole_or_refused(): void
    {
        $order = $this->onlineOrderWithSession();
        $row = DB::table('payments')->where('id', $order['payment']->id());
        $whole = ['status' => 'captured', 'captured_at' => now(), 'provider_reference' => 'pi_1', 'provider_mode' => 'test'];

        foreach ([
            'captured without captured_at' => ['captured_at' => null, 'provider_mode' => null] + $whole,
            'captured_at without captured' => ['status' => 'pending'] + $whole,
            'without a reference' => ['provider_reference' => null] + $whole,
            'without a mode' => ['provider_mode' => null] + $whole,
            'an unknown mode' => ['provider_mode' => 'demo'] + $whole,
            'a mode on a payment that is not captured' => ['provider_mode' => 'test'],
            'also confirmed by staff' => ['confirmed_at' => now()] + $whole,
            'also voided' => ['voided_at' => now()] + $whole,
        ] as $case => $values) {
            $this->assertDatabaseRefuses(3819, fn () => (clone $row)->update($values), $case);
        }

        $this->assertSame(1, (clone $row)->update($whole));
    }

    public function test_one_provider_payment_settles_one_payment_in_the_whole_shop(): void
    {
        $first = $this->onlineOrderWithSession();
        $second = $this->onlineOrderWithSession();
        $this->assertSame([null, null], DB::table('payments')->pluck('provider_reference')->all(), 'rows with no reference stay free');
        $values = ['status' => 'captured', 'captured_at' => now(), 'provider_reference' => 'pi_1', 'provider_mode' => 'test'];
        DB::table('payments')->where('id', $first['payment']->id())->update($values);

        $this->assertDatabaseRefuses(1062, fn () => DB::table('payments')->where('id', $second['payment']->id())->update($values), 'the same reference on another order');
    }

    public function test_one_live_session_per_payment(): void
    {
        $order = $this->onlineOrderWithSession();
        $insert = fn (array $with = []) => DB::table('payment_sessions')->insert($this->sessionRow($order, $with));

        $this->assertDatabaseRefuses(1062, fn () => $insert(['status' => 'creating']), 'a second live session');
        $insert();
        $insert();
        $this->assertSame(3, DB::table('payment_sessions')->count(), 'any number of finished ones');

        $order['session']->markExpired();
        app(\EasyCo\Payment\Contracts\PaymentSessionRepository::class)->save($order['session']);
        $insert(['status' => 'creating']);
        $this->assertSame(1, DB::table('payment_sessions')->whereNotNull('live_payment_id')->count());
    }

    public function test_the_other_rules_of_a_session(): void
    {
        $order = $this->onlineOrderWithSession();
        $insert = fn (array $with) => DB::table('payment_sessions')->insert($this->sessionRow($order, $with));
        $paid = ['status' => 'paid', 'paid_at' => now(), 'provider_session_reference' => 'cs_p', 'provider_payment_reference' => 'pi_p', 'paid_amount_minor' => 2000, 'paid_amount_currency' => 'EUR'];

        $this->assertDatabaseRefuses(1062, fn () => $insert(['public_id' => $order['session']->publicId()]), 'our id twice');
        $this->assertDatabaseRefuses(1062, fn () => $insert(['provider_session_reference' => $order['session']->providerSessionReference()]), 'the provider session twice');

        foreach (array_keys($paid) as $column) {
            $this->assertDatabaseRefuses(3819, fn () => $insert([$column => $column === 'status' ? 'expired' : null] + $paid), "paid without {$column}");
        }

        foreach ([
            'a reason on a session that is not paid' => ['unmatched_reason' => 'order_closed'],
            'a reason nobody knows' => ['unmatched_reason' => 'because'] + $paid,
            'open without what the provider said' => ['status' => 'open'],
            'an unknown status' => ['status' => 'lost'],
            'an unknown mode' => ['mode' => 'demo'],
            'no money asked' => ['amount_minor' => 0],
        ] as $case => $with) {
            if ($case === 'open without what the provider said') {
                DB::table('payment_sessions')->where('id', $order['session']->id())->update(['status' => 'expired']);
            }
            $this->assertDatabaseRefuses(3819, fn () => $insert($with), $case);
        }

        $insert($paid);
        $this->assertDatabaseRefuses(1062, fn () => $insert(['provider_session_reference' => 'cs_q'] + $paid), 'the provider payment twice');
        $this->assertDatabaseRefuses(1451, fn () => DB::table('payments')->where('id', $order['payment']->id())->delete(), 'a payment with sessions is not deleted');
    }

    public function test_the_names_are_short_and_the_indexes_exist(): void
    {
        $names = [...array_column(Schema::getIndexes('payment_sessions'), 'name'), 'pse_payment_fk', 'pay_method_reference_unique'];

        foreach ($names as $name) {
            $this->assertLessThan(64, strlen($name));
        }

        $this->assertContains('pay_method_reference_unique', array_column(Schema::getIndexes('payments'), 'name'));
        $this->assertSame(['status', 'expires_at'], collect(Schema::getIndexes('payment_sessions'))->firstWhere('name', 'pse_status_expires_idx')['columns']);
    }

    public function test_both_go_down_and_up_again(): void
    {
        $create = fn (string $table): string => (string) ((array) DB::selectOne("SHOW CREATE TABLE {$table}"))['Create Table'];
        $before = [$create('payments'), $create('payment_sessions')];

        $this->migration(self::SESSIONS)->down();
        $this->migration(self::PAYMENTS)->down();
        $this->assertFalse(Schema::hasTable('payment_sessions'));
        $this->assertFalse(Schema::hasColumns('payments', ['captured_at']));
        $this->assertStringNotContainsString('pay_captured_at_check', $create('payments'));

        $this->migration(self::PAYMENTS)->up();
        $this->migration(self::SESSIONS)->up();
        $strip = static fn (string $sql): string => (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql);
        $this->assertSame(array_map($strip, $before), [$strip($create('payments')), $strip($create('payment_sessions'))]);
    }

    public function test_up_stops_on_a_row_that_breaks_a_rule_names_only_ids_and_changes_nothing(): void
    {
        $this->migration(self::SESSIONS)->down();
        $this->migration(self::PAYMENTS)->down();
        $insert = static fn (string $order, string $status, ?string $reference): int => (int) DB::table('payments')->insertGetId([
            'order_id' => $order, 'method' => 'card', 'amount_minor' => 100, 'amount_currency' => 'EUR', 'status' => $status, 'provider_reference' => $reference, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $captured = $insert('order-1', 'captured', 'SECRET-REF');
        $this->assertStops($this->migration(self::PAYMENTS)->up(...), [$captured]);
        DB::table('payments')->delete();

        $twice = [$insert('order-1', 'pending', 'SECRET-REF'), $insert('order-2', 'failed', 'SECRET-REF')];
        $insert('order-3', 'pending', null);
        $insert('order-4', 'pending', null);
        $this->assertStops($this->migration(self::PAYMENTS)->up(...), $twice);
        $this->assertFalse(Schema::hasColumn('payments', 'captured_at'), 'nothing was changed');
    }

    public function test_down_refuses_while_it_would_destroy_the_record_of_money(): void
    {
        $order = $this->onlineOrderWithSession(OrderStatus::PLACED);
        app(\App\Services\ProviderPaymentRecorder::class)->record($order['fact']);

        $this->assertStops($this->migration(self::PAYMENTS)->down(...), [(int) $order['payment']->id()]);

        try {
            $this->migration(self::SESSIONS)->down();
            $this->fail('payment_sessions holds a row.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Nothing was changed', $e->getMessage());
        }

        $this->assertTrue(Schema::hasTable('payment_sessions'));
    }

    /** @param list<int> $ids */
    private function assertStops(Closure $migrate, array $ids): void
    {
        try {
            $migrate();
            $this->fail('the migration must stop.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('payments.id '.implode(', ', $ids).' ', $e->getMessage());
            $this->assertStringContainsString('Nothing was changed', $e->getMessage());
            $this->assertStringNotContainsString('SECRET-REF', $e->getMessage());
        }
    }
}
