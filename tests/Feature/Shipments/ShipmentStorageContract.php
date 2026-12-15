<?php

namespace Tests\Feature\Shipments;

use DateTimeImmutable;
use EasyCo\Shipments\CreatedParcel;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipments\Exceptions\ShipmentConflictException;
use EasyCo\Shipments\Persistence\Eloquent\EloquentShipmentRepository;
use EasyCo\Shipments\Persistence\Eloquent\UniqueViolation;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the shipments tables guarantee on EVERY driver (MySQL and SQLite): the same tests run in ShipmentPersistenceTest (MySQL, the CI
 * database) and ShipmentSqliteTest (an in-memory SQLite). courier-integration-design.md §15.3 D1, §15.9 row 3a.2.
 *
 * Collisions are read through UniqueViolation (SQLSTATE 23000 + the driver code), never by message text.
 */
trait ShipmentStorageContract
{
    private function repository(): EloquentShipmentRepository
    {
        return new EloquentShipmentRepository();
    }

    private function spec(int $parcels = 1): ShipmentSpec
    {
        return new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER,
            currency: 'EUR',
            parcels: array_map(static fn (int $i): ShipmentParcelSpec => new ShipmentParcelSpec(500 * $i, 1 + $i), range(1, $parcels)),
            destinationRef: 'LOCKER-1',
            originRef: 'WH-1',
            serviceCode: 'standard',
            codMinor: 1250,
            declaredValueMinor: 1250,
            options: ['size_codes' => [2], 'allow_return' => true],
            requestSnapshot: ['reference' => 'x', 'amount' => '12.50'],
        );
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-30 10:00:00.123456');
    }

    /** A new requesting shipment of the order, with the attempt the repository suggests (or the given one), stored. */
    private function stored(string $orderId = 'ord-1', ?int $attempt = null, int $parcels = 1): Shipment
    {
        $shipment = Shipment::request($orderId, $attempt ?? $this->repository()->nextAttemptFor($orderId), 'boxnow', $this->spec($parcels), 7, $this->now());
        $this->repository()->save($shipment);

        return $shipment;
    }

    private function reload(Shipment $shipment): Shipment
    {
        return $this->repository()->findById((string) $shipment->id());
    }

    /** @param list<CreatedParcel>|null $answer */
    private function created(Shipment $shipment, ?array $answer = null): void
    {
        $shipment->markCreated('D-'.Str::random(8), 'TRK1', $answer ?? [new CreatedParcel(1, 'P-'.Str::random(8), 'TRK1')], $this->now());
        $this->repository()->save($shipment);
    }

    /** @return array<string, mixed> a complete raw row of `shipments`, for the tests that bypass the aggregate */
    private function rawShipment(array $override = []): array
    {
        return [...[
            'id' => (string) Str::ulid(), 'order_id' => 'raw-1', 'carrier_code' => 'boxnow', 'attempt' => 1, 'reference' => 'raw-1#1', 'state' => 'requesting',
            'destination_kind' => 'locker', 'currency' => 'EUR', 'weight_grams' => 500, 'parcel_count' => 1, 'payer' => 'sender',
        ], ...$override];
    }

    private function violationOf(callable $write): QueryException
    {
        try {
            $write();
        } catch (QueryException $e) {
            return $e;
        }

        $this->fail('the database should have refused the write');
    }

    // ---- one live shipment per order -----------------------------------------------------------------------------------------------------------------

    public function test_a_second_live_shipment_for_the_same_order_is_refused_by_the_database_and_turned_into_live_exists(): void
    {
        $first = $this->stored('ord-1', 1);

        // another attempt number, so ONLY the generated live_key can refuse it
        $second = Shipment::request('ord-1', 2, 'boxnow', $this->spec(), 7, $this->now());

        try {
            $this->repository()->save($second);
            $this->fail('a second live shipment must be refused');
        } catch (ShipmentConflictException $e) {
            $this->assertSame(ShipmentConflictException::LIVE_EXISTS, $e->reason);
        }

        $this->assertNull($second->id(), 'a refused shipment is not stored');
        $this->assertSame($first->id(), $this->repository()->findLiveByOrderId('ord-1')->id());
        $this->assertSame(1, DB::table('shipments')->where('order_id', 'ord-1')->count());
    }

    public function test_the_live_key_alone_rejects_a_raw_second_live_row_and_the_violation_is_read_by_sqlstate_and_driver_code(): void
    {
        DB::table('shipments')->insert($this->rawShipment(['attempt' => 1, 'state' => 'created']));

        $e = $this->violationOf(fn () => DB::table('shipments')->insert($this->rawShipment(['attempt' => 2, 'state' => 'unknown'])));

        $this->assertTrue(UniqueViolation::is($e));
        $this->assertSame('23000', $e->errorInfo[0]);
        $this->assertContains((int) $e->errorInfo[1], [1062, 19]);
    }

    public function test_the_order_and_attempt_unique_key_alone_rejects_a_raw_second_row_with_the_same_attempt(): void
    {
        // two FINAL rows have no live_key (NULL), so only (order_id, attempt) can refuse the second
        DB::table('shipments')->insert($this->rawShipment(['attempt' => 1, 'state' => 'failed']));

        $e = $this->violationOf(fn () => DB::table('shipments')->insert($this->rawShipment(['attempt' => 1, 'state' => 'cancelled'])));

        $this->assertTrue(UniqueViolation::is($e));
    }

    public function test_final_shipments_do_not_collide_on_the_live_key_and_two_orders_can_each_have_a_live_one(): void
    {
        DB::table('shipments')->insert($this->rawShipment(['attempt' => 1, 'state' => 'failed']));
        DB::table('shipments')->insert($this->rawShipment(['attempt' => 2, 'state' => 'cancelled']));
        DB::table('shipments')->insert($this->rawShipment(['attempt' => 3, 'state' => 'created']));
        DB::table('shipments')->insert($this->rawShipment(['order_id' => 'raw-2', 'reference' => 'raw-2#1', 'attempt' => 1, 'state' => 'created']));

        $this->assertSame(4, DB::table('shipments')->count());
        $this->assertSame(['raw-1', 'raw-2'], DB::table('shipments')->whereNotNull('live_key')->orderBy('live_key')->pluck('live_key')->all());
    }

    public function test_a_taken_attempt_number_of_a_final_shipment_is_attempt_taken_not_live_exists(): void
    {
        $first = $this->stored('ord-1', 1);
        $first->markFailed('rejected', $this->now());
        $this->repository()->save($first);

        try {
            $this->repository()->save(Shipment::request('ord-1', 1, 'boxnow', $this->spec(), 7, $this->now()));
            $this->fail('attempt 1 is taken');
        } catch (ShipmentConflictException $e) {
            $this->assertSame(ShipmentConflictException::ATTEMPT_TAKEN, $e->reason);
        }
    }

    // ---- a new attempt ------------------------------------------------------------------------------------------------------------------------------

    public function test_after_failed_or_cancelled_a_new_attempt_with_attempt_plus_one_is_accepted(): void
    {
        $first = $this->stored('ord-1');
        $this->assertSame(1, $first->attempt());
        $first->markFailed('rejected', $this->now());
        $this->repository()->save($first);

        $second = $this->stored('ord-1');
        $this->assertSame(2, $second->attempt());
        $this->created($second);
        $second->requestCancel($this->now(), 7);
        $second->markCancelled($this->now(), 7);
        $this->repository()->save($second);

        $third = $this->stored('ord-1');
        $this->assertSame(3, $third->attempt());
        $this->assertSame($third->id(), $this->repository()->findLiveByOrderId('ord-1')->id());
        $this->assertSame([1, 2, 3], array_map(static fn (Shipment $s): int => $s->attempt(), $this->repository()->findByOrderId('ord-1')));
    }

    public function test_while_unknown_no_new_attempt_is_accepted_and_after_staff_resolve_it_not_created_one_is(): void
    {
        $first = $this->stored('ord-1');
        $first->markUnknown('timeout', $this->now());
        $this->repository()->save($first);

        try {
            $this->stored('ord-1');
            $this->fail('an unknown shipment blocks a new attempt');
        } catch (ShipmentConflictException $e) {
            $this->assertSame(ShipmentConflictException::LIVE_EXISTS, $e->reason);
        }

        $first->resolveNotCreated($this->now(), 9);
        $this->repository()->save($first);

        $this->assertSame(2, $this->stored('ord-1')->attempt());
    }

    public function test_every_live_state_blocks_a_new_attempt(): void
    {
        foreach (['requesting', 'created', 'cancel_requested'] as $i => $state) {
            $orderId = 'ord-live-'.$i;
            $shipment = $this->stored($orderId);

            if ($state !== 'requesting') {
                $this->created($shipment);
            }

            if ($state === 'cancel_requested') {
                $shipment->requestCancel($this->now(), 7);
                $this->repository()->save($shipment);
            }

            $this->assertSame(ShipmentState::from($state), $this->reload($shipment)->state());

            try {
                $this->stored($orderId);
                $this->fail("a {$state} shipment must block a new attempt");
            } catch (ShipmentConflictException $e) {
                $this->assertSame(ShipmentConflictException::LIVE_EXISTS, $e->reason, $state);
            }
        }
    }

    // ---- the round trip -----------------------------------------------------------------------------------------------------------------------------

    public function test_a_shipment_with_parcels_and_events_round_trips(): void
    {
        $shipment = $this->stored('ord-9', 1, 2);
        $this->created($shipment, [new CreatedParcel(1, 'PA', 'TRKA'), new CreatedParcel(2, 'PB', 'TRKB')]);
        $shipment->recordLabelStored('labels/ord-9.pdf', $this->now());
        $this->repository()->save($shipment);

        $this->assertNotNull($shipment->id());
        $this->assertSame(26, strlen((string) $shipment->id()));
        $this->assertSame([], $shipment->pendingEvents(), 'stored rows are no longer pending');

        $back = $this->reload($shipment);

        $this->assertSame('ord-9', $back->orderId());
        $this->assertSame('ord-9-1', $back->reference());
        $this->assertSame(ShipmentState::CREATED, $back->state());
        $this->assertSame($shipment->externalId(), $back->externalId());
        $this->assertSame('labels/ord-9.pdf', $back->labelPath());
        $this->assertSame(1250, $back->codMinor());
        $this->assertSame(1250, $back->declaredValueMinor());
        $this->assertSame(1500, $back->weightGrams());
        $this->assertSame(2, $back->parcelCount());
        $this->assertSame(['size_codes' => [2], 'allow_return' => true], $back->options());
        $this->assertEquals(['reference' => 'x', 'amount' => '12.50'], $back->requestSnapshot(), 'a MySQL JSON column does not keep the order of an object\'s keys');
        $this->assertSame(7, $back->createdBy());
        $this->assertSame(DestinationKind::LOCKER, $back->destinationKind());

        $this->assertSame(['PA', 'PB'], array_map(static fn ($p): ?string => $p->externalParcelId, $back->parcels()));
        $this->assertSame([2, 3], array_map(static fn ($p): ?int => $p->sizeCode, $back->parcels()));
        $this->assertSame(['TRKA', 'TRKB'], array_map(static fn ($p): ?string => $p->trackingNumber, $back->parcels()));

        $events = $back->recordedEvents();
        $this->assertSame(['created', 'label_stored'], array_map(static fn ($e): string => $e->transition->value, $events));
        $this->assertSame([$shipment->recordedEvents()[0]->id(), $shipment->recordedEvents()[1]->id()], array_map(static fn ($e): ?int => $e->id(), $events));
        $this->assertNotNull($events[0]->id(), 'the event id is what the hook eventKey shpe:<id> is built from');
        $this->assertSame($this->now()->format('Y-m-d H:i:s.u'), $events[0]->occurredAt->format('Y-m-d H:i:s.u'), 'microseconds survive');
    }

    public function test_a_stored_shipment_can_be_saved_again_and_a_new_move_adds_only_its_own_row(): void
    {
        $shipment = $this->stored('ord-1', 1);
        $this->repository()->save($shipment);
        $this->created($shipment);

        $back = $this->reload($shipment);
        $back->requestCancel($this->now(), 7);
        $this->repository()->save($back);
        $back->requestCancel($this->now(), 7);
        $this->repository()->save($back);

        $this->assertSame(['created#1', 'cancel_requested#1', 'cancel_requested#2'], array_map(
            static fn ($e): string => $e->transition->value.'#'.$e->ordinal,
            $this->reload($shipment)->recordedEvents(),
        ));
        $this->assertSame(3, DB::table('shipment_events')->where('shipment_id', $shipment->id())->count());
    }

    public function test_an_order_without_a_shipment_has_none_and_the_first_attempt_is_one(): void
    {
        $this->assertNull($this->repository()->findLiveByOrderId('nobody'));
        $this->assertNull($this->repository()->findById((string) Str::ulid()));
        $this->assertSame([], $this->repository()->findByOrderId('nobody'));
        $this->assertSame(1, $this->repository()->nextAttemptFor('nobody'));
    }

    // ---- the history --------------------------------------------------------------------------------------------------------------------------------

    public function test_the_database_refuses_a_second_history_row_with_the_same_dedupe_key(): void
    {
        $shipment = $this->stored('ord-1', 1);
        $this->created($shipment);

        $row = ['shipment_id' => $shipment->id(), 'source' => 'system', 'transition' => 'created', 'occurred_at' => '2026-11-30 10:00:00', 'dedupe_key' => $shipment->id().':created:1'];
        $e = $this->violationOf(fn () => DB::table('shipment_events')->insert($row));

        $this->assertTrue(UniqueViolation::is($e));
        $this->assertSame(1, DB::table('shipment_events')->where('shipment_id', $shipment->id())->count());
    }

    public function test_the_repository_turns_a_dedupe_collision_into_duplicate_event(): void
    {
        $shipment = $this->stored('ord-1', 1);
        $this->created($shipment);
        $shipment->requestCancel($this->now(), 7);
        $this->repository()->save($shipment);

        // two copies loaded in the SAME stored state both ask to cancel again: the state does not move, so the compare-and-swap lets both
        // through, and the second one's history row (cancel_requested:2) is what the unique dedupe key refuses
        $copyA = $this->reload($shipment);
        $copyB = $this->reload($shipment);
        $copyA->requestCancel($this->now(), 1);
        $copyB->requestCancel($this->now(), 2);
        $this->repository()->save($copyA);

        try {
            $this->repository()->save($copyB);
            $this->fail('the same history row twice must be refused');
        } catch (ShipmentConflictException $e) {
            $this->assertSame(ShipmentConflictException::DUPLICATE_EVENT, $e->reason);
        }

        $this->assertSame(1, DB::table('shipment_events')->where('dedupe_key', $shipment->id().':cancel_requested:2')->count());
    }

    public function test_a_shipment_moved_by_someone_else_is_stale(): void
    {
        $shipment = $this->stored('ord-1', 1);
        $other = $this->reload($shipment);

        $shipment->markFailed('rejected', $this->now());
        $this->repository()->save($shipment);

        $other->markUnknown('timeout', $this->now());

        try {
            $this->repository()->save($other);
            $this->fail('the second writer must be refused');
        } catch (ShipmentConflictException $e) {
            $this->assertSame(ShipmentConflictException::STALE, $e->reason);
        }

        $this->assertSame(ShipmentState::FAILED, $this->reload($shipment)->state());
    }

    public function test_a_courier_id_is_unique_per_courier(): void
    {
        $first = $this->stored('ord-1', 1);
        $first->markCreated('SAME', 'TRK1', [new CreatedParcel(1, 'P1')], $this->now());
        $this->repository()->save($first);

        $second = $this->stored('ord-2', 1);
        $second->markCreated('SAME', 'TRK2', [new CreatedParcel(1, 'P2')], $this->now());

        try {
            $this->repository()->save($second);
            $this->fail('the same courier id twice must be refused');
        } catch (ShipmentConflictException $e) {
            $this->assertSame(ShipmentConflictException::EXTERNAL_ID_TAKEN, $e->reason);
        }

        $this->assertSame(ShipmentState::REQUESTING, $this->reload($second)->state(), 'the refused move was rolled back');
        $this->assertSame(0, DB::table('shipment_events')->where('shipment_id', $second->id())->count());
    }

    public function test_the_unique_violation_helper_ignores_what_is_not_a_unique_violation(): void
    {
        $e = $this->violationOfAnything(fn () => DB::table('shipment_events')->insert(['shipment_id' => str_repeat('Z', 26), 'source' => 'system', 'transition' => 'created', 'occurred_at' => '2026-11-30 10:00:00', 'dedupe_key' => 'k']));

        // MySQL: a missing parent is 1452, not 1062; SQLite reports every constraint as 19, so only the non-QueryException case is asserted there
        $this->assertFalse(UniqueViolation::is(new \RuntimeException('1062 Duplicate entry')));
        $this->assertFalse(UniqueViolation::is(new QueryException('x', 'select 1', [], new \PDOException('Duplicate entry'))));

        if (DB::getDriverName() === 'mysql') {
            $this->assertFalse(UniqueViolation::is($e));
        }
    }

    private function violationOfAnything(callable $write): \Throwable
    {
        try {
            $write();
        } catch (\Throwable $e) {
            return $e;
        }

        return new \RuntimeException('no error');
    }
}
