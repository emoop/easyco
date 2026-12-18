<?php

namespace EasyCo\CourierBoxNow;

use EasyCo\Shipping\Carrier\CourierRedactor;
use EasyCo\Shipping\Carrier\ParcelSpec;
use EasyCo\Shipping\Carrier\ShipmentError;
use EasyCo\Shipping\Carrier\ShipmentRequest;
use EasyCo\Values\EmailAddress;

/**
 * Builds the body of `POST /api/v1/delivery-requests` from a ShipmentRequest (courier-integration-design.md §15.3 D2-D4) and the
 * snapshot that may be stored for it. The snapshot has NO name, phone or e-mail and no header (the order is their source).
 *
 * Throws BoxNowLocalRefusal, before anything is sent, for what BOX NOW would refuse anyway or what we cannot send.
 */
final class BoxNowDeliveryRequest
{
    public const CURRENCIES = ['EUR'];

    /** BOX NOW's own limit for amountToBeCollected is 0-5000 (P408): above it is refused here, before sending. */
    public const MAX_COD_MINOR = 500000;

    /**
     * ONE documented constant, a PLACEHOLDER until the owner decides (design §15.3 D3): the guide says "send 1 when unknown", the web
     * page says 0 (VERIFY on the Sandbox). Used for a parcel without a weight. No option for it.
     */
    public const FALLBACK_WEIGHT_GRAMS = ParcelSpec::UNKNOWN_WEIGHT_FALLBACK_GRAMS;

    public const SIZES = ['1', '2', '3'];

    /** A reference / id that is safe to put into a URL path. */
    public const SAFE_ID = '/^[A-Za-z0-9_-]{1,64}$/D';

    /** The merchant's optional order-number prefix (courier option `order_number_prefix`): letters and digits, at most 8. */
    public const PREFIX_PATTERN = '/^[A-Za-z0-9]{0,8}$/D';

    /** BOX NOW's own maximum lengths (OpenAPI v1.72): contact name and e-mail 255. */
    public const MAX_CONTACT_LENGTH = 255;

    /**
     * THE one place BOX NOW's `orderNumber` is made: the optional prefix + OUR reference (`Shipment::reference()`, e.g. `49-1`), so
     * a test site with prefix `TEST` sends `TEST49-1` and can never collide with a real number. The whole value must still be safe in
     * a URL path (the order's labels) and at most 64 characters.
     *
     * @throws BoxNowLocalRefusal
     */
    public static function orderNumber(string $reference, ?string $prefix = null): string
    {
        $prefix ??= '';

        if (preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            throw new BoxNowLocalRefusal(ShipmentError::REJECTED, 'bad_prefix');
        }

        $number = $prefix.$reference;

        if (preg_match(self::SAFE_ID, $number) !== 1) {
            throw new BoxNowLocalRefusal(ShipmentError::REJECTED, 'bad_reference');
        }

        return $number;
    }

    /** @return array{body: array<string, mixed>, snapshot: array<string, mixed>} */
    public static function build(ShipmentRequest $request): array
    {
        if (! in_array($request->currency, self::CURRENCIES, true)) {
            throw new BoxNowLocalRefusal(ShipmentError::CURRENCY_UNSUPPORTED);
        }

        if (! $request->isPickupPoint()) {
            throw new BoxNowLocalRefusal(ShipmentError::LOCKER_UNAVAILABLE, 'no_locker');
        }

        $prefix = $request->options['order_number_prefix'] ?? null;

        if ($prefix !== null && ! is_string($prefix)) {
            throw new BoxNowLocalRefusal(ShipmentError::REJECTED, 'bad_prefix');
        }

        $reference = $request->idempotencyReference;
        $number = self::orderNumber($reference, $prefix);

        foreach ([$request->recipientName, $request->recipientEmail, $request->originContactName, $request->originContactEmail] as $contact) {
            if ($contact !== null && mb_strlen($contact) > self::MAX_CONTACT_LENGTH) {
                throw new BoxNowLocalRefusal(ShipmentError::REJECTED, 'field_too_long');
            }
        }

        if (self::blank($request->originRef) || self::blank($request->originContactName) || self::blank($request->originContactEmail) || ! self::e164($request->originContactPhone)) {
            throw new BoxNowLocalRefusal(ShipmentError::NOT_CONFIGURED);
        }

        if (! self::e164($request->recipientPhone)) {
            throw new BoxNowLocalRefusal(ShipmentError::PHONE_INVALID);
        }

        if ($request->recipientEmail === null || EmailAddress::tryFrom($request->recipientEmail) === null) {
            throw new BoxNowLocalRefusal(ShipmentError::REJECTED, 'recipient_email');
        }

        $cod = $request->cashOnDeliveryMinor ?? 0;

        if ($cod > self::MAX_COD_MINOR) {
            throw new BoxNowLocalRefusal(ShipmentError::REJECTED, 'cod_limit');
        }

        $parcels = $request->parcels !== [] ? array_values($request->parcels) : [new ParcelSpec($request->weightGrams ?? 0)];

        if ($cod > 0 && count($parcels) > 1) {
            // BN-3 is not answered: a COD order has exactly one parcel (the shop's own restriction, §15.5).
            throw new BoxNowLocalRefusal(ShipmentError::REJECTED, 'cod_multi_parcel');
        }

        foreach ($parcels as $parcel) {
            if ($parcel->sizeCode === null || ! in_array($parcel->sizeCode, self::SIZES, true)) {
                throw new BoxNowLocalRefusal(ShipmentError::REJECTED, 'size_invalid');
            }
        }

        // D3: COD -> invoiceValue = amountToBeCollected = the pending COD payment; prepaid -> "0.00" (BN-4: still to verify on the Sandbox).
        $money = BoxNowMoney::format($cod);
        $mode = $cod > 0 ? 'cod' : 'prepaid';
        // COUR-3a.6 (BN-3): the item `value` is the REAL goods value the shop sells (the order's items subtotal: before an order-level discount, without
        // delivery), for a COD and a prepaid parcel alike; several parcels share it. `invoiceValue` and `amountToBeCollected` stay what the customer pays.
        // With no goods value (zero / unknown) the old behaviour stays: a COD parcel carries the collected amount, a prepaid one "0.00".
        $goods = max(0, $request->goodsValueMinor);
        $itemValues = $goods > 0 ? self::shares($goods, count($parcels)) : ($cod > 0 ? [$money] : self::shares(0, count($parcels)));
        $items = [];
        $snapshotItems = [];

        foreach ($parcels as $index => $parcel) {
            $id = $number.'-'.($index + 1);
            $itemValue = $itemValues[$index] ?? $money;
            $weight = self::kilograms($parcel->weightGrams);
            $size = (int) $parcel->sizeCode;

            $items[] = [
                'id' => $id,
                // Neutral on purpose: the order number only, no product, no person.
                'name' => 'Order '.$request->orderId,
                'value' => $itemValue,
                'weight' => $weight,
                'compartmentSize' => $size,
            ];
            $snapshotItems[] = ['id' => $id, 'value' => $itemValue, 'weight' => $weight, 'compartment_size' => $size];
        }

        $body = [
            'orderNumber' => $number,
            'invoiceValue' => $money,
            'paymentMode' => $mode,
            'amountToBeCollected' => $money,
            // COUR-3a.6 (owner decision): a parcel the customer does not collect may come back to the shop through BOX NOW; the shop sends TRUE.
            'allowReturn' => true,
            'origin' => [
                'contactNumber' => self::compact((string) $request->originContactPhone),
                'contactEmail' => (string) $request->originContactEmail,
                'contactName' => (string) $request->originContactName,
                'locationId' => (string) $request->originRef,
            ],
            'destination' => [
                'contactNumber' => self::compact($request->recipientPhone),
                'contactEmail' => $request->recipientEmail,
                'contactName' => $request->recipientName,
                'locationId' => (string) $request->pickupPointReference,
            ],
            'items' => $items,
        ];

        $snapshot = CourierRedactor::redact([
            'reference' => $reference,
            'order_number' => $number,
            'payment_mode' => $mode,
            'invoice_value' => $money,
            'amount_to_be_collected' => $money,
            'allow_return' => true,
            'currency' => $request->currency,
            'origin_location_id' => (string) $request->originRef,
            'destination_location_id' => (string) $request->pickupPointReference,
            'items' => $snapshotItems,
        ]);

        return ['body' => $body, 'snapshot' => $snapshot];
    }

    /**
     * Splits an amount in minor units over `$count` parcels without losing a cent (the remainder goes to the first ones); each as BOX NOW's money string.
     *
     * @return list<string>
     */
    private static function shares(int $minor, int $count): array
    {
        $count = max(1, $count);
        $base = intdiv($minor, $count);
        $rest = $minor % $count;
        $out = [];

        for ($i = 0; $i < $count; $i++) {
            $out[] = BoxNowMoney::format($base + ($i < $rest ? 1 : 0));
        }

        return $out;
    }

    /** Whole grams -> kilograms as a number (1600 -> 1.6). An unknown or zero weight -> the one fallback constant. */
    public static function kilograms(int $grams): float
    {
        return round(($grams > 0 ? $grams : self::FALLBACK_WEIGHT_GRAMS) / 1000, 3);
    }

    private static function e164(?string $phone): bool
    {
        return $phone !== null && preg_match('/^\+[1-9][0-9]{7,14}$/D', self::compact($phone)) === 1;
    }

    private static function compact(string $phone): string
    {
        return preg_replace('/[\s()-]+/', '', $phone) ?? '';
    }

    private static function blank(?string $value): bool
    {
        return $value === null || trim($value) === '';
    }
}
