<?php

namespace App\Shipments;

use App\Enums\OrderRefusalReason;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipping\Carrier\LabelDocument;

/**
 * What a ShipmentService call answers: a typed result, never a raw exception for a business outcome (courier-integration-design.md §15.4).
 *
 * `kind` is WHAT HAPPENED; `code` is a closed code: a courier / gateway code of §15.6 (`cod_not_allowed`, `unknown_outcome`, `cannot_cancel`, ...) for a
 * recorded attempt, or a REFUSAL reason (the constants below) when nothing was attempted. A result carries no customer data, no courier text, no URL.
 */
final class ShipmentResult
{
    // kinds
    public const CREATED = 'created';

    public const FAILED = 'failed';

    public const UNKNOWN = 'unknown';

    /** Nothing was attempted and no row was written: see `code` (a REFUSAL reason). */
    public const REFUSED = 'refused';

    public const CANCELLED = 'cancelled';

    /** The cancel started: some parcel may be cancelled, the shipment is `cancel_requested`. */
    public const CANCEL_PENDING = 'cancel_pending';

    /** Every parcel answered with a clear refusal: nothing changed (state and history as they were). */
    public const CANCEL_REFUSED = 'cancel_refused';

    /** The shipment was already cancelled: nothing was called, nothing written. */
    public const ALREADY_CANCELLED = 'already_cancelled';

    /** A lookup that found nothing, or failed: the shipment stays as it was. */
    public const STILL_UNKNOWN = 'still_unknown';

    public const LABEL = 'label';

    public const LABEL_UNAVAILABLE = 'label_unavailable';

    // refusal reasons (nothing attempted, no row)
    public const REFUSAL_ORDER_NOT_FOUND = 'order_not_found';

    public const REFUSAL_ORDER_NOT_CONFIRMED = 'order_not_confirmed';

    /** The order was edited between the moment it was read for the voucher and the moment the attempt would be written. Nothing was called. */
    public const REFUSAL_ORDER_CHANGED = 'order_changed';

    public const REFUSAL_BANK_TRANSFER_UNPAID = 'bank_transfer_unpaid';

    /** module_api 1.12: an online payment (or one of an unknown method) has not been received. */
    public const REFUSAL_ONLINE_PAYMENT_UNPAID = 'online_payment_unpaid';

    public const REFUSAL_COURIER_NOT_READY = 'courier_not_ready';

    public const REFUSAL_NOT_CONFIGURED = 'not_configured';

    public const REFUSAL_NOT_A_LOCKER_ORDER = 'not_a_locker_order';

    public const REFUSAL_PHONE_INVALID = 'phone_invalid';

    public const REFUSAL_COD_STATE_UNCLEAR = 'cod_state_unclear';

    /** module_api 1.11 (CollectOnDeliveryRows): the items and the delivery do not add up to the amount to collect, or a line cannot be stated. */
    public const REFUSAL_COD_ROWS_MISMATCH = 'cod_rows_mismatch';

    public const REFUSAL_ORDER_INCOMPLETE = 'order_incomplete';

    public const REFUSAL_BAD_SIZE = 'bad_size';

    /** module_api 1.3: a value of a module's own panel (`voucherInput.*`) is not valid. Neutral: it names no courier and no field. */
    public const REFUSAL_BAD_INPUT = 'bad_input';

    /**
     * SEC-5d (ShipmentDraftVerifier): a draft a module's assembler returned says something the core knows otherwise. Each is a refusal BEFORE any lock, row or call; the
     * module's draft never decides these facts, the core's own reading of the order does.
     */
    public const REFUSAL_DRAFT_ORDER_MISMATCH = 'draft_order_mismatch';

    public const REFUSAL_DRAFT_CARRIER_MISMATCH = 'draft_carrier_mismatch';

    public const REFUSAL_DRAFT_COD_MISMATCH = 'draft_cod_mismatch';

    public const REFUSAL_DRAFT_PHONE_MISMATCH = 'draft_phone_mismatch';

    /** The order already has a live shipment (the database guard, `live_key`): `shipment` is that one. */
    public const REFUSAL_ALREADY_LIVE = 'already_live';

    public const REFUSAL_SHIPMENT_NOT_FOUND = 'shipment_not_found';

    public const REFUSAL_NOT_UNKNOWN = 'not_unknown';

    /** A `requesting` shipment younger than ShipmentService::REQUESTING_STALE_AFTER_SECONDS: the first call may still be running. Nothing was called. */
    public const REFUSAL_STILL_REQUESTING = 'still_requesting';

    public const REFUSAL_NOT_CANCELLABLE = 'not_cancellable';

    public const REFUSAL_NOT_CREATED = 'not_created';

    private function __construct(
        public readonly string $kind,
        public readonly ?string $code = null,
        public readonly ?Shipment $shipment = null,
        /** After a created shipment: did the order take the tracking number? null = not applicable. */
        public readonly ?bool $trackingRecorded = null,
        public readonly ?LabelDocument $label = null,
        /** VAL-2d: the one field of the module's panel a refusal names (already checked by RefusedField), or null. */
        public readonly ?RefusedField $field = null,
    ) {}

    public static function refused(string $reason, ?Shipment $shipment = null, ?RefusedField $field = null): self
    {
        return new self(self::REFUSED, $reason, $shipment, null, null, $field);
    }

    /** The same refusal without or with another field (the order page keeps only a key its panel binds). */
    public function withField(?RefusedField $field): self
    {
        return new self($this->kind, $this->code, $this->shipment, $this->trackingRecorded, $this->label, $field);
    }

    public static function created(Shipment $shipment, ?bool $trackingRecorded): self
    {
        return new self(self::CREATED, null, $shipment, $trackingRecorded);
    }

    public static function failed(Shipment $shipment, string $code): self
    {
        return new self(self::FAILED, $code, $shipment);
    }

    public static function unknown(Shipment $shipment, string $code): self
    {
        return new self(self::UNKNOWN, $code, $shipment);
    }

    public static function of(string $kind, Shipment $shipment, ?string $code = null): self
    {
        return new self($kind, $code, $shipment);
    }

    public static function label(LabelDocument $label): self
    {
        return new self(self::LABEL, null, null, null, $label);
    }

    public static function labelUnavailable(string $code): self
    {
        return new self(self::LABEL_UNAVAILABLE, $code);
    }

    /** The voucher refusal that says what the shipping rule said. */
    public static function refusalForPayment(OrderRefusalReason $reason): string
    {
        return $reason === OrderRefusalReason::ONLINE_PAYMENT_NOT_RECEIVED ? self::REFUSAL_ONLINE_PAYMENT_UNPAID : self::REFUSAL_BANK_TRANSFER_UNPAID;
    }

    public function isRefused(): bool
    {
        return $this->kind === self::REFUSED;
    }

    /** Never prints a label or a shipment. */
    public function __debugInfo(): array
    {
        return ['kind' => $this->kind, 'code' => $this->code, 'shipment' => $this->shipment?->id()];
    }
}
