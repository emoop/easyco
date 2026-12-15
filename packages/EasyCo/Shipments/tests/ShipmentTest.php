<?php

namespace EasyCo\Shipments\Tests;

use DateTimeImmutable;
use EasyCo\Shipments\CreatedParcel;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Enums\ShipmentEventSource;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipments\Enums\ShipmentTransition;
use EasyCo\Shipments\Exceptions\InvalidShipmentTransitionException;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The state machine of the Shipment aggregate (courier-integration-design.md §6.2, §15.4): every allowed move and every refused one. */
final class ShipmentTest extends TestCase
{
    private const MOVES = ['markCreated', 'markFailed', 'markUnknown', 'resolveCreated', 'resolveNotCreated', 'requestCancel', 'markCancelled', 'recordLabelStored'];

    /** @var array<string, list<ShipmentState>> the states each move may start from */
    private const ALLOWED_FROM = [
        'markCreated' => [ShipmentState::REQUESTING],
        'markFailed' => [ShipmentState::REQUESTING],
        'markUnknown' => [ShipmentState::REQUESTING],
        'resolveCreated' => [ShipmentState::UNKNOWN],
        'resolveNotCreated' => [ShipmentState::UNKNOWN],
        'requestCancel' => [ShipmentState::CREATED, ShipmentState::CANCEL_REQUESTED],
        'markCancelled' => [ShipmentState::CANCEL_REQUESTED],
        'recordLabelStored' => [ShipmentState::CREATED],
    ];

    private function at(string $time = '2026-11-30 10:00:00'): DateTimeImmutable
    {
        return new DateTimeImmutable($time);
    }

    private function spec(int $parcels = 1): ShipmentSpec
    {
        return new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER,
            currency: 'EUR',
            parcels: array_map(static fn (int $i): ShipmentParcelSpec => new ShipmentParcelSpec(1000 * $i, 2), range(1, $parcels)),
            destinationRef: 'LOCKER-1',
            codMinor: 1250,
            declaredValueMinor: 1250,
        );
    }

    private function requesting(int $parcels = 1): Shipment
    {
        return Shipment::request('ord-1', 1, 'boxnow', $this->spec($parcels), 7, $this->at());
    }

    /** @return list<CreatedParcel> */
    private function answer(int $parcels = 1): array
    {
        return array_map(static fn (int $i): CreatedParcel => new CreatedParcel($i, 'P'.$i, 'TRK'.$i), range(1, $parcels));
    }

    /** Walks a new shipment to a state by LEGAL moves only. */
    private function inState(ShipmentState $state): Shipment
    {
        $shipment = $this->requesting();

        switch ($state) {
            case ShipmentState::REQUESTING:
                break;
            case ShipmentState::CREATED:
                $shipment->markCreated('D1', 'TRK1', $this->answer(), $this->at());
                break;
            case ShipmentState::FAILED:
                $shipment->markFailed('rejected', $this->at());
                break;
            case ShipmentState::UNKNOWN:
                $shipment->markUnknown('timeout', $this->at());
                break;
            case ShipmentState::CANCEL_REQUESTED:
                $shipment->markCreated('D1', 'TRK1', $this->answer(), $this->at());
                $shipment->requestCancel($this->at(), 7);
                break;
            case ShipmentState::CANCELLED:
                $shipment->markCreated('D1', 'TRK1', $this->answer(), $this->at());
                $shipment->requestCancel($this->at(), 7);
                $shipment->markCancelled($this->at(), 7);
                break;
        }

        return $shipment;
    }

    private function apply(Shipment $shipment, string $move): void
    {
        match ($move) {
            'markCreated' => $shipment->markCreated('D2', 'TRK2', $this->answer(), $this->at('2026-11-30 11:00:00')),
            'markFailed' => $shipment->markFailed('rejected', $this->at('2026-11-30 11:00:00')),
            'markUnknown' => $shipment->markUnknown('timeout', $this->at('2026-11-30 11:00:00')),
            'resolveCreated' => $shipment->resolveCreated('D2', 'TRK2', $this->answer(), $this->at('2026-11-30 11:00:00'), 9),
            'resolveNotCreated' => $shipment->resolveNotCreated($this->at('2026-11-30 11:00:00'), 9),
            'requestCancel' => $shipment->requestCancel($this->at('2026-11-30 11:00:00'), 9),
            'markCancelled' => $shipment->markCancelled($this->at('2026-11-30 11:00:00'), 9),
            'recordLabelStored' => $shipment->recordLabelStored('labels/1.pdf', $this->at('2026-11-30 11:00:00')),
        };
    }

    /** @return array<string, array{ShipmentState, string, bool}> every state x every move */
    public static function matrix(): array
    {
        $rows = [];

        foreach (ShipmentState::cases() as $state) {
            foreach (self::MOVES as $move) {
                $rows[$state->value.' / '.$move] = [$state, $move, in_array($state, self::ALLOWED_FROM[$move], true)];
            }
        }

        return $rows;
    }

    #[DataProvider('matrix')]
    public function test_a_move_is_allowed_from_its_states_and_refused_from_every_other(ShipmentState $from, string $move, bool $allowed): void
    {
        $shipment = $this->inState($from);
        $eventsBefore = count($shipment->recordedEvents());

        if ($allowed) {
            $this->apply($shipment, $move);
            $this->assertCount($eventsBefore + 1, $shipment->recordedEvents(), 'one allowed move writes exactly one history row');

            return;
        }

        try {
            $this->apply($shipment, $move);
            $this->fail("{$move} from {$from->value} should have been refused");
        } catch (InvalidShipmentTransitionException $e) {
            $this->assertSame($from->isFinal() ? InvalidShipmentTransitionException::FINAL_STATE : InvalidShipmentTransitionException::WRONG_STATE, $e->reason);
        }

        $this->assertSame($from, $shipment->state(), 'a refused move changes nothing');
        $this->assertCount($eventsBefore, $shipment->recordedEvents(), 'a refused move writes no history row');
    }

    public function test_the_destination_states_of_the_allowed_moves(): void
    {
        $created = $this->inState(ShipmentState::REQUESTING);
        $created->markCreated('D1', 'TRK1', $this->answer(), $this->at());
        $this->assertSame(ShipmentState::CREATED, $created->state());

        $unknown = $this->inState(ShipmentState::UNKNOWN);
        $resolved = clone $unknown;
        $unknown->resolveCreated('D1', 'TRK1', $this->answer(), $this->at(), 9);
        $resolved->resolveNotCreated($this->at(), 9);
        $this->assertSame(ShipmentState::CREATED, $unknown->state(), 'unknown -> created (resolved)');
        $this->assertSame(ShipmentState::FAILED, $resolved->state(), 'unknown -> failed (resolved)');

        $partial = $this->inState(ShipmentState::CANCEL_REQUESTED);
        $partial->requestCancel($this->at(), 7);
        $this->assertSame(ShipmentState::CANCEL_REQUESTED, $partial->state(), 'a partial cancel stays cancel_requested');
    }

    public function test_the_live_states_are_the_four_the_database_guards(): void
    {
        $live = array_filter(ShipmentState::cases(), static fn (ShipmentState $state): bool => $state->isLive());

        $this->assertEqualsCanonicalizing(['requesting', 'created', 'unknown', 'cancel_requested'], array_map(static fn (ShipmentState $s): string => $s->value, array_values($live)));
        $this->assertTrue($this->inState(ShipmentState::CREATED)->isLive());
        $this->assertFalse($this->inState(ShipmentState::CANCELLED)->isLive());
        $this->assertFalse($this->inState(ShipmentState::FAILED)->isLive());
    }

    public function test_the_history_names_each_transition_and_numbers_a_repeat(): void
    {
        $shipment = $this->inState(ShipmentState::CANCEL_REQUESTED);
        $shipment->requestCancel($this->at(), 7);
        $shipment->markCancelled($this->at(), 7);

        $names = array_map(static fn ($e): string => $e->transition->value.'#'.$e->ordinal, $shipment->recordedEvents());
        $this->assertSame(['created#1', 'cancel_requested#1', 'cancel_requested#2', 'cancelled#1'], $names);
        $this->assertSame('SHIP:cancel_requested:2', $shipment->recordedEvents()[2]->dedupeKey('SHIP'));

        $resolved = $this->inState(ShipmentState::UNKNOWN);
        $resolved->resolveNotCreated($this->at(), 9);
        $this->assertSame([ShipmentTransition::UNKNOWN, ShipmentTransition::RESOLVED_NOT_CREATED], array_map(static fn ($e) => $e->transition, $resolved->recordedEvents()));
        $this->assertSame(ShipmentEventSource::STAFF, $resolved->recordedEvents()[1]->source);
        $this->assertSame(9, $resolved->recordedEvents()[1]->staffId);
    }

    public function test_a_new_shipment_is_requesting_with_its_reference_parcels_and_totals(): void
    {
        $shipment = $this->requesting(2);

        $this->assertSame(ShipmentState::REQUESTING, $shipment->state());
        $this->assertSame('ord-1-1', $shipment->reference());
        $this->assertSame(2, $shipment->parcelCount());
        $this->assertSame(3000, $shipment->weightGrams());
        $this->assertSame([1, 2], array_map(static fn ($p): int => $p->seq, $shipment->parcels()));
        $this->assertNull($shipment->id());
        $this->assertNull($shipment->storedState());
        $this->assertSame([], $shipment->pendingEvents(), 'asking for a shipment is not yet a history row');
    }

    public function test_creating_fills_the_ids_and_the_error_of_an_unknown_is_cleared_when_staff_resolve_it(): void
    {
        $shipment = $this->inState(ShipmentState::UNKNOWN);
        $this->assertSame('timeout', $shipment->errorCode());

        $shipment->resolveCreated('D9', 'TRK9', $this->answer(), $this->at(), 9);

        $this->assertSame('D9', $shipment->externalId());
        $this->assertSame('TRK9', $shipment->trackingNumber());
        $this->assertSame('P1', $shipment->parcels()[0]->externalParcelId);
        $this->assertNull($shipment->errorCode());
    }

    public function test_a_failure_keeps_its_closed_code_and_a_resolve_as_not_created_keeps_it_as_history(): void
    {
        $failed = $this->inState(ShipmentState::FAILED);
        $this->assertSame('rejected', $failed->errorCode());
        $this->assertNotNull($failed->errorAt());

        $unknown = $this->inState(ShipmentState::UNKNOWN);
        $unknown->resolveNotCreated($this->at(), 9);
        $this->assertSame('timeout', $unknown->errorCode());
    }

    public function test_the_courier_answer_must_match_the_parcels_and_a_bad_answer_changes_nothing(): void
    {
        $shipment = $this->requesting(2);

        foreach ([[], $this->answer(1), [...$this->answer(2), new CreatedParcel(3, 'P3')], [new CreatedParcel(1, 'A'), new CreatedParcel(1, 'B')]] as $bad) {
            try {
                $shipment->markCreated('D1', 'TRK1', $bad, $this->at());
                $this->fail('a mismatching answer should be refused');
            } catch (InvalidShipmentTransitionException $e) {
                $this->assertSame(InvalidShipmentTransitionException::PARCELS_MISMATCH, $e->reason);
            }

            $this->assertSame(ShipmentState::REQUESTING, $shipment->state());
            $this->assertNull($shipment->externalId());
            $this->assertSame([], $shipment->pendingEvents());
        }
    }

    /** @return array<string, array{callable(): mixed}> */
    public static function badInput(): array
    {
        $spec = static fn (array $over = []): ShipmentSpec => new ShipmentSpec(...[...['destinationKind' => DestinationKind::OFFICE, 'currency' => 'EUR', 'parcels' => [new ShipmentParcelSpec(100)]], ...$over]);

        return [
            'a negative cod' => [fn () => $spec(['codMinor' => -1])],
            'a negative declared value' => [fn () => $spec(['declaredValueMinor' => -1])],
            'a negative weight' => [fn () => new ShipmentParcelSpec(-1)],
            'no parcels' => [fn () => $spec(['parcels' => []])],
            'a lower-case currency' => [fn () => $spec(['currency' => 'eur'])],
            'attempt 0' => [fn () => Shipment::request('o', 0, 'boxnow', $spec(), null, new DateTimeImmutable())],
            'a blank order id' => [fn () => Shipment::request(' ', 1, 'boxnow', $spec(), null, new DateTimeImmutable())],
            'a carrier code with a space' => [fn () => Shipment::request('o', 1, 'box now', $spec(), null, new DateTimeImmutable())],
            'a blank parcel id' => [fn () => new CreatedParcel(1, ' ')],
            'a free-text error code' => [function () use ($spec): void {
                Shipment::request('o', 1, 'boxnow', $spec(), null, new DateTimeImmutable())->markFailed('Server said: no!', new DateTimeImmutable());
            }],
        ];
    }

    /** @param callable(): mixed $build */
    #[DataProvider('badInput')]
    public function test_bad_input_is_refused_when_it_is_built(callable $build): void
    {
        $this->expectException(InvalidArgumentException::class);

        $build();
    }

    public function test_a_label_is_recorded_only_while_created_and_with_a_path(): void
    {
        $shipment = $this->inState(ShipmentState::CREATED);
        $shipment->recordLabelStored('labels/1.pdf', $this->at());

        $this->assertSame('labels/1.pdf', $shipment->labelPath());
        $this->assertSame(ShipmentState::CREATED, $shipment->state());

        $this->expectException(InvalidArgumentException::class);
        $shipment->recordLabelStored(' ', $this->at());
    }
}
