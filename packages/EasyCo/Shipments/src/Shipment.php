<?php

namespace EasyCo\Shipments;

use DateTimeImmutable;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Enums\ShipmentEventSource;
use EasyCo\Shipments\Enums\ShipmentPayer;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipments\Enums\ShipmentTransition;
use EasyCo\Shipments\Exceptions\InvalidShipmentTransitionException;
use EasyCo\Shipping\Carrier\TrackingNumber;
use InvalidArgumentException;
use LogicException;

/**
 * One courier waybill for one order, with its parcels and its history (courier-integration-design.md §6.1, §6.2, §15.3, §15.4).
 *
 * THE STATE MACHINE. Every move names the states it starts from and REFUSES any other (InvalidShipmentTransitionException), as Order does:
 *
 *   request()                 -> requesting
 *   requesting --markCreated--> created
 *   requesting --markFailed---> failed      (nothing was created at the courier: safe to try again with attempt + 1)
 *   requesting --markUnknown--> unknown     (we cannot tell; never retried automatically)
 *   unknown --resolveCreated--> created     (staff: «Създаден е»)
 *   unknown --resolveNotCreated--> failed   (staff: «Не е създаден»)
 *   created | cancel_requested --requestCancel--> cancel_requested   (a partial cancel stays here; asking again is allowed)
 *   cancel_requested --markCancelled--> cancelled
 *   created --recordLabelStored--> created  (no state change; a history row)
 *   cancelled and failed are FINAL: nothing leaves them. A new attempt is a NEW shipment (rule 4).
 *
 * LIVE states (requesting, created, unknown, cancel_requested) are unique per order: the database enforces it (`live_key`), and the repository
 * turns a collision into ShipmentConflictException.
 *
 * NO FRAMEWORK, NO ORDER: `orderId` is a plain id (rule 9). Staff ids are plain ints. Every move that changes anything records ONE ShipmentEvent
 * (pending until the repository stores it); `recordedEvents()` lists the stored ones and the pending ones.
 *
 * The courier status (`carrier_status`) is the business of COUR-3b: it is read and kept here, never written by a move.
 */
final class Shipment
{
    private const MAX_CODE = 64;

    /** @var list<ShipmentEvent> the stored history, oldest first */
    private array $storedEvents;

    /** @var list<ShipmentEvent> written by a move and not yet stored */
    private array $pendingEvents = [];

    /** The state as it was last stored (null for a new shipment): the repository's compare-and-swap. */
    private ?ShipmentState $storedState;

    /**
     * @param  list<ShipmentParcel>  $parcels
     * @param  list<ShipmentEvent>  $events
     * @param  array<string, mixed>  $options
     * @param  ?array<string, mixed>  $requestSnapshot
     * @param  ?array<string, mixed>  $responseSnapshot
     */
    private function __construct(
        private ?string $id,
        private readonly string $orderId,
        private readonly string $carrierCode,
        private readonly int $attempt,
        private ShipmentState $state,
        private readonly DestinationKind $destinationKind,
        private readonly ?string $destinationRef,
        private readonly ?string $originRef,
        private readonly ?string $serviceCode,
        private readonly ?int $codMinor,
        private readonly string $currency,
        private readonly ?int $declaredValueMinor,
        private readonly ShipmentPayer $payer,
        private readonly array $options,
        private ?string $externalId,
        private ?string $trackingNumber,
        private ?string $carrierStatus,
        private ?string $labelPath,
        private ?int $createdBy,
        private ?int $cancelledBy,
        private ?array $requestSnapshot,
        private ?array $responseSnapshot,
        private ?string $errorCode,
        private ?DateTimeImmutable $errorAt,
        private ?DateTimeImmutable $createdAt,
        private ?DateTimeImmutable $updatedAt,
        private ?DateTimeImmutable $cancelledAt,
        private array $parcels,
        array $events,
        ?ShipmentState $storedState,
    ) {
        $this->storedEvents = $events;
        $this->storedState = $storedState;
    }

    /** A new shipment, `requesting`, attempt number given by the caller (the next free one for the order). */
    public static function request(string $orderId, int $attempt, string $carrierCode, ShipmentSpec $spec, ?int $createdBy, DateTimeImmutable $at): self
    {
        if (trim($orderId) === '' || mb_strlen($orderId) > 40) {
            throw new InvalidArgumentException('An order id is 1 to 40 characters.');
        }

        if ($attempt < 1) {
            throw new InvalidArgumentException('An attempt number starts at 1.');
        }

        if (preg_match('/^[a-z0-9_-]{1,32}$/', $carrierCode) !== 1) {
            throw new InvalidArgumentException('A carrier code is 1 to 32 lower-case letters, digits, "_" or "-".');
        }

        $parcels = [];

        foreach ($spec->parcels as $index => $parcelSpec) {
            $parcels[] = new ShipmentParcel($index + 1, $parcelSpec->weightGrams, $parcelSpec->sizeCode);
        }

        return new self(
            id: null,
            orderId: $orderId,
            carrierCode: $carrierCode,
            attempt: $attempt,
            state: ShipmentState::REQUESTING,
            destinationKind: $spec->destinationKind,
            destinationRef: $spec->destinationRef,
            originRef: $spec->originRef,
            serviceCode: $spec->serviceCode,
            codMinor: $spec->codMinor,
            currency: $spec->currency,
            declaredValueMinor: $spec->declaredValueMinor,
            payer: $spec->payer,
            options: $spec->options,
            externalId: null,
            trackingNumber: null,
            carrierStatus: null,
            labelPath: null,
            createdBy: $createdBy,
            cancelledBy: null,
            requestSnapshot: $spec->requestSnapshot,
            responseSnapshot: null,
            errorCode: null,
            errorAt: null,
            createdAt: $at,
            updatedAt: $at,
            cancelledAt: null,
            parcels: $parcels,
            events: [],
            storedState: null,
        );
    }

    /**
     * Rebuilds a stored shipment (the repository's only way in). Nothing is validated again: what is stored was validated when it was written,
     * and the database's own constraints stand behind it.
     *
     * @param  list<ShipmentParcel>  $parcels
     * @param  list<ShipmentEvent>  $events  oldest first
     * @param  array<string, mixed>  $options
     * @param  ?array<string, mixed>  $requestSnapshot
     * @param  ?array<string, mixed>  $responseSnapshot
     */
    public static function reconstituteFromStorage(
        string $id,
        string $orderId,
        string $carrierCode,
        int $attempt,
        ShipmentState $state,
        DestinationKind $destinationKind,
        ?string $destinationRef,
        ?string $originRef,
        ?string $serviceCode,
        ?int $codMinor,
        string $currency,
        ?int $declaredValueMinor,
        ShipmentPayer $payer,
        array $options,
        ?string $externalId,
        ?string $trackingNumber,
        ?string $carrierStatus,
        ?string $labelPath,
        ?int $createdBy,
        ?int $cancelledBy,
        ?array $requestSnapshot,
        ?array $responseSnapshot,
        ?string $errorCode,
        ?DateTimeImmutable $errorAt,
        ?DateTimeImmutable $createdAt,
        ?DateTimeImmutable $updatedAt,
        ?DateTimeImmutable $cancelledAt,
        array $parcels,
        array $events,
    ): self {
        return new self(
            $id, $orderId, $carrierCode, $attempt, $state, $destinationKind, $destinationRef, $originRef, $serviceCode, $codMinor, $currency,
            $declaredValueMinor, $payer, $options, $externalId, $trackingNumber, $carrierStatus, $labelPath, $createdBy, $cancelledBy,
            $requestSnapshot, $responseSnapshot, $errorCode, $errorAt, $createdAt, $updatedAt, $cancelledAt, $parcels, $events, $state,
        );
    }

    // ---- the moves -------------------------------------------------------------------------------------------------------------------------------

    /**
     * requesting -> created: the courier answered with its id and one id per parcel.
     *
     * @param  list<CreatedParcel>  $answer  exactly one per parcel of the shipment
     * @param  ?array<string, mixed>  $responseSnapshot  the WHITELISTED response (§15.3), or null
     */
    public function markCreated(string $externalId, ?string $trackingNumber, array $answer, DateTimeImmutable $at, ?array $responseSnapshot = null, ShipmentEventSource $source = ShipmentEventSource::SYSTEM, ?int $staffId = null): void
    {
        $this->guard([ShipmentState::REQUESTING], 'create');
        $this->becomeCreated($externalId, $trackingNumber, $answer, $at, $responseSnapshot, ShipmentTransition::CREATED, $source, $staffId);
    }

    /** unknown -> created: staff found the waybill at the courier («Създаден е»). The parcel numbers are what they typed. */
    public function resolveCreated(string $externalId, ?string $trackingNumber, array $answer, DateTimeImmutable $at, ?int $staffId, ?array $responseSnapshot = null): void
    {
        $this->guard([ShipmentState::UNKNOWN], 'resolve as created');
        $this->becomeCreated($externalId, $trackingNumber, $answer, $at, $responseSnapshot, ShipmentTransition::RESOLVED_CREATED, ShipmentEventSource::STAFF, $staffId);
        $this->errorCode = null;
        $this->errorAt = null;
    }

    /** requesting -> failed: a definite refusal; nothing was created at the courier. `$errorCode` is a closed code (§15.6). */
    public function markFailed(string $errorCode, DateTimeImmutable $at, ?array $responseSnapshot = null, ShipmentEventSource $source = ShipmentEventSource::SYSTEM, ?int $staffId = null): void
    {
        $this->guard([ShipmentState::REQUESTING], 'fail');
        $this->setError($errorCode, $at);
        $this->state = ShipmentState::FAILED;
        $this->responseSnapshot = $responseSnapshot;
        $this->touch($at);
        $this->record(ShipmentTransition::FAILED, $source, $at, $staffId);
    }

    /** requesting -> unknown: the outcome cannot be told; never retried automatically. */
    public function markUnknown(string $errorCode, DateTimeImmutable $at, ?array $responseSnapshot = null, ShipmentEventSource $source = ShipmentEventSource::SYSTEM, ?int $staffId = null): void
    {
        $this->guard([ShipmentState::REQUESTING], 'mark unknown');
        $this->setError($errorCode, $at);
        $this->state = ShipmentState::UNKNOWN;
        $this->responseSnapshot = $responseSnapshot;
        $this->touch($at);
        $this->record(ShipmentTransition::UNKNOWN, $source, $at, $staffId);
    }

    /** unknown -> failed: staff checked and nothing exists at the courier («Не е създаден»); a new attempt is allowed. The error code stays as history. */
    public function resolveNotCreated(DateTimeImmutable $at, ?int $staffId): void
    {
        $this->guard([ShipmentState::UNKNOWN], 'resolve as not created');
        $this->state = ShipmentState::FAILED;
        $this->touch($at);
        $this->record(ShipmentTransition::RESOLVED_NOT_CREATED, ShipmentEventSource::STAFF, $at, $staffId);
    }

    /** created | cancel_requested -> cancel_requested. Asking again (after a timed-out or partial cancel) is allowed and writes another history row. */
    public function requestCancel(DateTimeImmutable $at, ?int $staffId, ShipmentEventSource $source = ShipmentEventSource::STAFF): void
    {
        $this->guard([ShipmentState::CREATED, ShipmentState::CANCEL_REQUESTED], 'request cancel');
        $this->state = ShipmentState::CANCEL_REQUESTED;
        $this->touch($at);
        $this->record(ShipmentTransition::CANCEL_REQUESTED, $source, $at, $staffId);
    }

    /** cancel_requested -> cancelled: EVERY parcel answered success (a partial cancel is not this call). */
    public function markCancelled(DateTimeImmutable $at, ?int $staffId, ShipmentEventSource $source = ShipmentEventSource::STAFF): void
    {
        $this->guard([ShipmentState::CANCEL_REQUESTED], 'cancel');
        $this->state = ShipmentState::CANCELLED;
        $this->cancelledBy = $staffId;
        $this->cancelledAt = $at;
        $this->touch($at);
        $this->record(ShipmentTransition::CANCELLED, $source, $at, $staffId);
    }

    /** The label is stored (a path on the PRIVATE disk): no state change, one history row. Only while `created`. */
    public function recordLabelStored(string $labelPath, DateTimeImmutable $at, ShipmentEventSource $source = ShipmentEventSource::SYSTEM, ?int $staffId = null): void
    {
        $this->guard([ShipmentState::CREATED], 'store a label');

        if (trim($labelPath) === '' || mb_strlen($labelPath) > 255) {
            throw new InvalidArgumentException('A label path is 1 to 255 characters.');
        }

        $this->labelPath = $labelPath;
        $this->touch($at);
        $this->record(ShipmentTransition::LABEL_STORED, $source, $at, $staffId);
    }

    // ---- reading ---------------------------------------------------------------------------------------------------------------------------------

    public function id(): ?string
    {
        return $this->id;
    }

    public function orderId(): string
    {
        return $this->orderId;
    }

    public function carrierCode(): string
    {
        return $this->carrierCode;
    }

    public function attempt(): int
    {
        return $this->attempt;
    }

    /** "<orderId>-<attempt>" (e.g. "49-1"; it goes into a URL path at the courier): what the courier is given as our reference. */
    public function reference(): string
    {
        return $this->orderId.'-'.$this->attempt;
    }

    public function state(): ShipmentState
    {
        return $this->state;
    }

    public function isLive(): bool
    {
        return $this->state->isLive();
    }

    public function destinationKind(): DestinationKind
    {
        return $this->destinationKind;
    }

    public function destinationRef(): ?string
    {
        return $this->destinationRef;
    }

    public function originRef(): ?string
    {
        return $this->originRef;
    }

    public function serviceCode(): ?string
    {
        return $this->serviceCode;
    }

    public function codMinor(): ?int
    {
        return $this->codMinor;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function declaredValueMinor(): ?int
    {
        return $this->declaredValueMinor;
    }

    public function payer(): ShipmentPayer
    {
        return $this->payer;
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        return $this->options;
    }

    public function externalId(): ?string
    {
        return $this->externalId;
    }

    public function trackingNumber(): ?string
    {
        return $this->trackingNumber;
    }

    public function carrierStatus(): ?string
    {
        return $this->carrierStatus;
    }

    public function labelPath(): ?string
    {
        return $this->labelPath;
    }

    public function createdBy(): ?int
    {
        return $this->createdBy;
    }

    public function cancelledBy(): ?int
    {
        return $this->cancelledBy;
    }

    /** @return ?array<string, mixed> */
    public function requestSnapshot(): ?array
    {
        return $this->requestSnapshot;
    }

    /** @return ?array<string, mixed> */
    public function responseSnapshot(): ?array
    {
        return $this->responseSnapshot;
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    public function errorAt(): ?DateTimeImmutable
    {
        return $this->errorAt;
    }

    public function createdAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): ?DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function cancelledAt(): ?DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    /** @return list<ShipmentParcel> */
    public function parcels(): array
    {
        return $this->parcels;
    }

    public function parcelCount(): int
    {
        return count($this->parcels);
    }

    public function weightGrams(): int
    {
        return array_sum(array_map(static fn (ShipmentParcel $parcel): int => $parcel->weightGrams, $this->parcels));
    }

    /** @return list<ShipmentEvent> the stored history and then the pending rows, oldest first */
    public function recordedEvents(): array
    {
        return [...$this->storedEvents, ...$this->pendingEvents];
    }

    /** @return list<ShipmentEvent> written by a move and not yet stored: what the repository inserts next */
    public function pendingEvents(): array
    {
        return $this->pendingEvents;
    }

    // ---- the repository's side -------------------------------------------------------------------------------------------------------------------

    /** The state as it was last stored (null for a shipment never stored): the repository compares it with the row before it writes. */
    public function storedState(): ?ShipmentState
    {
        return $this->storedState;
    }

    /**
     * The repository calls this once the shipment, its parcels and its pending events are stored: it learns its id, the parcels learn theirs
     * (by `seq`), the pending rows become stored history. A one-time structural fill, not a change of a business fact (rule 7).
     *
     * @param  array<int, int>  $parcelIds  seq => storage id
     */
    public function markStored(string $id, array $parcelIds): void
    {
        if ($this->id !== null && $this->id !== $id) {
            throw new LogicException('A stored shipment keeps its id.');
        }

        $this->id = $id;
        $this->parcels = array_map(
            static fn (ShipmentParcel $parcel): ShipmentParcel => isset($parcelIds[$parcel->seq]) ? $parcel->withId($parcelIds[$parcel->seq]) : $parcel,
            $this->parcels,
        );
        $this->storedEvents = [...$this->storedEvents, ...$this->pendingEvents];
        $this->pendingEvents = [];
        $this->storedState = $this->state;
    }

    // ---- internals -------------------------------------------------------------------------------------------------------------------------------

    /** @param list<ShipmentState> $from */
    private function guard(array $from, string $move): void
    {
        if (! in_array($this->state, $from, true)) {
            throw InvalidShipmentTransitionException::from($this->state, $move);
        }
    }

    /** @param list<CreatedParcel> $answer */
    private function becomeCreated(string $externalId, ?string $trackingNumber, array $answer, DateTimeImmutable $at, ?array $responseSnapshot, ShipmentTransition $transition, ShipmentEventSource $source, ?int $staffId): void
    {
        if (trim($externalId) === '' || mb_strlen($externalId) > 64) {
            throw new InvalidArgumentException('A courier id is 1 to 64 characters.');
        }

        if ($trackingNumber !== null && ! TrackingNumber::isValid($trackingNumber)) {
            throw new InvalidArgumentException('A tracking number is '.TrackingNumber::MIN_LENGTH.' to '.TrackingNumber::MAX_LENGTH.' letters, digits or hyphens, or absent.');
        }

        $bySeq = [];

        foreach ($answer as $parcel) {
            if (! $parcel instanceof CreatedParcel) {
                throw new InvalidArgumentException('Every answer is a CreatedParcel.');
            }

            if (isset($bySeq[$parcel->seq])) {
                throw InvalidShipmentTransitionException::parcelsMismatch('a parcel is answered twice');
            }

            $bySeq[$parcel->seq] = $parcel;
        }

        $expected = array_map(static fn (ShipmentParcel $parcel): int => $parcel->seq, $this->parcels);
        $given = array_keys($bySeq);
        sort($given);

        if ($expected !== $given) {
            throw InvalidShipmentTransitionException::parcelsMismatch('expected parcels '.implode(',', $expected).', got '.implode(',', $given));
        }

        $this->parcels = array_map(static fn (ShipmentParcel $parcel): ShipmentParcel => $parcel->withCourierAnswer($bySeq[$parcel->seq]), $this->parcels);
        $this->externalId = $externalId;
        $this->trackingNumber = $trackingNumber;
        $this->state = ShipmentState::CREATED;
        $this->responseSnapshot = $responseSnapshot;
        $this->touch($at);
        $this->record($transition, $source, $at, $staffId);
    }

    private function setError(string $errorCode, DateTimeImmutable $at): void
    {
        if (preg_match('/^[a-z0-9_]{1,'.self::MAX_CODE.'}$/', $errorCode) !== 1) {
            throw new InvalidArgumentException('An error code is a closed code: lower-case letters, digits and "_".');
        }

        $this->errorCode = $errorCode;
        $this->errorAt = $at;
    }

    private function touch(DateTimeImmutable $at): void
    {
        $this->updatedAt = $at;
    }

    private function record(ShipmentTransition $transition, ShipmentEventSource $source, DateTimeImmutable $at, ?int $staffId): void
    {
        $ordinal = 1;

        foreach ($this->recordedEvents() as $event) {
            if ($event->transition === $transition) {
                $ordinal++;
            }
        }

        $this->pendingEvents[] = new ShipmentEvent($transition, $source, $ordinal, $at, $staffId);
    }
}
