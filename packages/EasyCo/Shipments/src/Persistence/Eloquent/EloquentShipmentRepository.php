<?php

namespace EasyCo\Shipments\Persistence\Eloquent;

use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Enums\ShipmentEventSource;
use EasyCo\Shipments\Enums\ShipmentPayer;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipments\Enums\ShipmentTransition;
use EasyCo\Shipments\Exceptions\ShipmentConflictException;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentEvent;
use EasyCo\Shipments\ShipmentParcel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Maps the Shipment aggregate onto `shipments`, `shipment_parcels` and `shipment_events`.
 *
 * save() is ONE transaction. A new shipment is INSERTed; a stored one is locked (SELECT ... FOR UPDATE), compared with the state it was loaded in
 * (a mismatch is STALE: someone else moved it), and updated. Parcels are written next, then the pending history rows (append-only: only INSERTs).
 * A unique-key collision is read by UniqueViolation (SQLSTATE 23000 + driver code), never by message text:
 *   - a new shipment: if the order has a live shipment now -> LIVE_EXISTS, else the attempt number was taken -> ATTEMPT_TAKEN;
 *   - a stored one: the only unique key it can hit is `(carrier_code, external_id)` -> EXTERNAL_ID_TAKEN;
 *   - a history row: DUPLICATE_EVENT.
 * Nothing is ever deleted (rule 4).
 */
final class EloquentShipmentRepository implements ShipmentRepository
{
    public function save(Shipment $shipment): void
    {
        $outcome = DB::transaction(function () use ($shipment): array {
            $id = $shipment->id() ?? (string) Str::ulid();

            if ($shipment->id() === null) {
                $this->insertShipment($shipment, $id);
            } else {
                $this->updateShipment($shipment);
            }

            $parcelIds = $this->writeParcels($shipment, $id);
            $this->writeEvents($shipment, $id);

            return [$id, $parcelIds];
        });

        [$id, $parcelIds] = $outcome;
        $shipment->markStored($id, $parcelIds);
    }

    public function findById(string $id): ?Shipment
    {
        $model = ShipmentModel::find($id);

        return $model === null ? null : $this->toDomain($model);
    }

    public function findLiveByOrderId(string $orderId): ?Shipment
    {
        $model = ShipmentModel::query()->where('order_id', $orderId)->whereIn('state', $this->liveStates())->first();

        return $model === null ? null : $this->toDomain($model);
    }

    /** @return list<Shipment> */
    public function findByOrderId(string $orderId): array
    {
        return ShipmentModel::query()->where('order_id', $orderId)->orderBy('attempt')->get()
            ->map(fn (ShipmentModel $model): Shipment => $this->toDomain($model))
            ->all();
    }

    public function nextAttemptFor(string $orderId): int
    {
        return ((int) ShipmentModel::query()->where('order_id', $orderId)->max('attempt')) + 1;
    }

    // ---- writing ---------------------------------------------------------------------------------------------------------------------------------

    private function insertShipment(Shipment $shipment, string $id): void
    {
        $model = new ShipmentModel();
        $model->forceFill(['id' => $id, 'order_id' => $shipment->orderId(), 'carrier_code' => $shipment->carrierCode(), 'attempt' => $shipment->attempt()]);
        $this->fillColumns($model, $shipment);

        try {
            $model->save();
        } catch (QueryException $e) {
            if (! UniqueViolation::is($e)) {
                throw $e;
            }

            throw ShipmentModel::query()->where('order_id', $shipment->orderId())->whereIn('state', $this->liveStates())->exists()
                ? ShipmentConflictException::liveExists($shipment->orderId())
                : ShipmentConflictException::attemptTaken($shipment->orderId(), $shipment->attempt());
        }
    }

    private function updateShipment(Shipment $shipment): void
    {
        $model = ShipmentModel::query()->lockForUpdate()->find($shipment->id());

        if ($model === null || $shipment->storedState() === null || $model->state !== $shipment->storedState()->value) {
            throw ShipmentConflictException::stale((string) $shipment->id());
        }

        $this->fillColumns($model, $shipment);

        try {
            $model->save();
        } catch (QueryException $e) {
            throw UniqueViolation::is($e) ? ShipmentConflictException::externalIdTaken() : $e;
        }
    }

    /** The columns a move can change, plus the facts fixed at the request (written once on insert, identical on update). */
    private function fillColumns(ShipmentModel $model, Shipment $shipment): void
    {
        $model->forceFill([
            'state' => $shipment->state()->value,
            'reference' => $shipment->reference(),
            'carrier_status' => $shipment->carrierStatus(),
            'external_id' => $shipment->externalId(),
            'tracking_number' => $shipment->trackingNumber(),
            'service_code' => $shipment->serviceCode(),
            'destination_kind' => $shipment->destinationKind()->value,
            'destination_ref' => $shipment->destinationRef(),
            'origin_ref' => $shipment->originRef(),
            'cod_minor' => $shipment->codMinor(),
            'currency' => $shipment->currency(),
            'declared_value_minor' => $shipment->declaredValueMinor(),
            'weight_grams' => $shipment->weightGrams(),
            'parcel_count' => $shipment->parcelCount(),
            'payer' => $shipment->payer()->value,
            'options' => $shipment->options(),
            'label_path' => $shipment->labelPath(),
            'created_by' => $shipment->createdBy(),
            'cancelled_by' => $shipment->cancelledBy(),
            'request_snapshot' => $shipment->requestSnapshot(),
            'response_snapshot' => $shipment->responseSnapshot(),
            'error_code' => $shipment->errorCode(),
            'error_at' => $shipment->errorAt(),
            'cancelled_at' => $shipment->cancelledAt(),
            'created_at' => $shipment->createdAt(),
            'updated_at' => $shipment->updatedAt(),
        ]);
    }

    /** @return array<int, int> seq => storage id */
    private function writeParcels(Shipment $shipment, string $shipmentId): array
    {
        $ids = [];

        foreach ($shipment->parcels() as $parcel) {
            $model = ShipmentParcelModel::query()->where('shipment_id', $shipmentId)->where('seq', $parcel->seq)->first() ?? new ShipmentParcelModel();
            $model->forceFill([
                'shipment_id' => $shipmentId,
                'seq' => $parcel->seq,
                'external_parcel_id' => $parcel->externalParcelId,
                'tracking_number' => $parcel->trackingNumber,
                'size_code' => $parcel->sizeCode,
                'weight_grams' => $parcel->weightGrams,
                'carrier_status' => $parcel->carrierStatus,
                'last_event_at' => $parcel->lastEventAt,
            ])->save();

            $ids[$parcel->seq] = (int) $model->id;
        }

        return $ids;
    }

    private function writeEvents(Shipment $shipment, string $shipmentId): void
    {
        foreach ($shipment->pendingEvents() as $event) {
            $model = new ShipmentEventModel();
            $model->forceFill([
                'shipment_id' => $shipmentId,
                'source' => $event->source->value,
                'transition' => $event->transition->value,
                'occurred_at' => $event->occurredAt,
                'received_at' => now(),
                'dedupe_key' => $event->dedupeKey($shipmentId),
                'cod_collected_minor' => $event->codCollectedMinor,
                'detail' => $event->detail,
                'staff_id' => $event->staffId,
            ]);

            try {
                $model->save();
            } catch (QueryException $e) {
                throw UniqueViolation::is($e) ? ShipmentConflictException::duplicateEvent($event->dedupeKey($shipmentId)) : $e;
            }

            $event->assignId((int) $model->id);
        }
    }

    // ---- reading ---------------------------------------------------------------------------------------------------------------------------------

    /** @return list<string> */
    private function liveStates(): array
    {
        return array_values(array_map(
            static fn (ShipmentState $state): string => $state->value,
            array_filter(ShipmentState::cases(), static fn (ShipmentState $state): bool => $state->isLive()),
        ));
    }

    private function toDomain(ShipmentModel $model): Shipment
    {
        $parcels = ShipmentParcelModel::query()->where('shipment_id', $model->id)->orderBy('seq')->get()
            ->map(static fn (ShipmentParcelModel $row): ShipmentParcel => new ShipmentParcel(
                seq: (int) $row->seq,
                weightGrams: (int) $row->weight_grams,
                sizeCode: $row->size_code === null ? null : (int) $row->size_code,
                externalParcelId: $row->external_parcel_id,
                trackingNumber: $row->tracking_number,
                carrierStatus: $row->carrier_status,
                lastEventAt: $row->last_event_at,
                id: (int) $row->id,
            ))->all();

        $ordinals = [];
        $events = ShipmentEventModel::query()->where('shipment_id', $model->id)->orderBy('id')->get()
            ->map(static function (ShipmentEventModel $row) use (&$ordinals): ShipmentEvent {
                $ordinals[$row->transition] = ($ordinals[$row->transition] ?? 0) + 1;

                return new ShipmentEvent(
                    transition: ShipmentTransition::from($row->transition),
                    source: ShipmentEventSource::from($row->source),
                    ordinal: $ordinals[$row->transition],
                    occurredAt: $row->occurred_at,
                    staffId: $row->staff_id === null ? null : (int) $row->staff_id,
                    codCollectedMinor: $row->cod_collected_minor === null ? null : (int) $row->cod_collected_minor,
                    detail: $row->detail,
                    id: (int) $row->id,
                );
            })->all();

        return Shipment::reconstituteFromStorage(
            id: (string) $model->id,
            orderId: $model->order_id,
            carrierCode: $model->carrier_code,
            attempt: (int) $model->attempt,
            state: ShipmentState::from($model->state),
            destinationKind: DestinationKind::from($model->destination_kind),
            destinationRef: $model->destination_ref,
            originRef: $model->origin_ref,
            serviceCode: $model->service_code,
            codMinor: $model->cod_minor === null ? null : (int) $model->cod_minor,
            currency: $model->currency,
            declaredValueMinor: $model->declared_value_minor === null ? null : (int) $model->declared_value_minor,
            payer: ShipmentPayer::from($model->payer),
            options: $model->options ?? [],
            externalId: $model->external_id,
            trackingNumber: $model->tracking_number,
            carrierStatus: $model->carrier_status,
            labelPath: $model->label_path,
            createdBy: $model->created_by === null ? null : (int) $model->created_by,
            cancelledBy: $model->cancelled_by === null ? null : (int) $model->cancelled_by,
            requestSnapshot: $model->request_snapshot,
            responseSnapshot: $model->response_snapshot,
            errorCode: $model->error_code,
            errorAt: $model->error_at,
            createdAt: $model->created_at,
            updatedAt: $model->updated_at,
            cancelledAt: $model->cancelled_at,
            parcels: $parcels,
            events: $events,
        );
    }
}
