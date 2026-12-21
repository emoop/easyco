<?php

namespace EasyCo\Order\Persistence\Eloquent;

use DateTimeImmutable;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Contracts\PhoneKeyReader;
use EasyCo\Order\Enums\OrderDeliveryType;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\IdentityKeys;
use EasyCo\Order\Order;
use EasyCo\Pricing\Money;

/**
 * Maps the Order entity onto `orders`. No unique-constraint collision
 * handling here — nothing about this entity is unique.
 */
final class EloquentOrderRepository implements OrderRepository
{
    public function __construct(private readonly PhoneKeyReader $phoneKeys)
    {
    }

    public function save(Order $order): void
    {
        $model = $order->id() !== null
            ? OrderModel::findOrFail($order->id())
            : new OrderModel();

        $model->client_id = $order->clientId();
        $model->account_id = $order->accountId();
        $model->transaction_id = $order->transactionId();
        $model->email = $order->email();
        $model->currency = $order->currency()->code();
        $model->subtotal_minor = $order->subtotal()->minorValue();
        $model->discount_minor = $order->discount()->minorValue();
        $model->shipping_minor = $order->shipping()->minorValue();
        $model->shipping_method_name = $order->shippingMethodName();
        $model->shipping_method_code = $order->shippingMethodCode();
        $model->shipping_courier = $order->shippingCourier();
        $model->shipping_delivery_type = $order->shippingDeliveryType();
        $model->shipping_service_code = $order->shippingServiceCode();
        $model->total_minor = $order->total()->minorValue();
        $model->applied_promotion_code = $order->appliedPromotionCode();
        $model->status = $order->status()->value;
        $model->placed_at = $order->placedAt();
        $model->address_id = $order->addressId();
        $model->delivery_type = $order->deliveryType()->value;
        $model->recipient_first_name = $order->recipientFirstName();
        $model->recipient_last_name = $order->recipientLastName();
        $model->phone = $order->phone();
        $model->country = $order->country();
        $model->city = $order->city();
        $model->postal_code = $order->postalCode();
        $model->address_line_1 = $order->addressLine1();
        $model->address_line_2 = $order->addressLine2();
        $model->carrier_code = $order->carrierCode();
        $model->pickup_point_reference = $order->pickupPointReference();
        $model->settlement = $order->settlement();
        $model->pickup_point_name = $order->pickupPointName();
        $model->pickup_point_address = $order->pickupPointAddress();
        $model->pickup_point_kind = $order->pickupPointKind();
        $model->region = $order->region();
        $model->customer_note = $order->customerNote();
        $model->terms_accepted_at = $order->termsAcceptedAt();
        $model->terms_version = $order->termsVersion();
        $model->confirmation_requested = $order->confirmationRequested();
        $model->call_before_shipping = $order->callBeforeShipping();
        $model->marketing_consent = $order->marketingConsent();
        $model->marketing_consent_text = $order->marketingConsentText();
        $model->parcel_weight_grams = $order->parcelWeightGrams();
        $model->recipient_email = $order->recipientEmail();
        $model->anonymised_at = $order->anonymisedAt();
        $model->edit_revision = $order->editRevision();
        // VAL-4d: the tracking number and the manual-price mark are the aggregate's own now (recordTracking(), markShippingPriceManual())
        $model->tracking_number = $order->trackingNumber();
        $model->shipping_price_is_manual = $order->shippingPriceIsManual();

        // THE IDENTITY KEYS (cod-protection-design.md section 2): derived from the order's own contact and delivery facts by the ONE
        // normaliser, written in the SAME insert as the order (no query of their own) and recomputed by every save, so an edit of the phone,
        // the name or the delivery place (OrderEditor) refreshes them by itself.
        // ACC-4b: an ANONYMISED order has NO identity keys (they are the email, the phone, the name and the place in a lookup form): the four stay NULL
        // on every later save too (a status change, a tracking number); the tests pin it (no CHECK: it would block rolling back the migration that adds the keys).
        if ($order->isAnonymised()) {
            $model->phone_key = $model->email_key = $model->name_key = $model->place_key = null;
        } else {
            $model->phone_key = $this->phoneKeys->key($order->phone(), $order->country());
            $model->email_key = IdentityKeys::email($order->email());
            $model->name_key = IdentityKeys::name($order->recipientFirstName(), $order->recipientLastName());
            $model->place_key = IdentityKeys::place(
                $order->deliveryType() === OrderDeliveryType::PICKUP_POINT,
                $order->country(),
                $order->city(),
                $order->addressLine1(),
                $order->carrierCode(),
                $order->pickupPointAddress(),
            );
        }

        $model->save();

        if ($order->id() === null) {
            $order->assignId((string) $model->id);
        }
    }

    public function findById(string $id): ?Order
    {
        $model = OrderModel::find($id);

        return $model !== null ? $this->toDomainOrder($model) : null;
    }

    /**
     * findById()'s locking sibling — the identical mapping and the identical
     * null, with `FOR UPDATE` on the read. One method, one difference; see
     * the contract's docblock for what the lock is for and when it means
     * anything at all.
     */
    public function findByIdForUpdate(string $id): ?Order
    {
        $model = OrderModel::query()->lockForUpdate()->find($id);

        return $model !== null ? $this->toDomainOrder($model) : null;
    }

    /** Excludes CANCELLED (order-lifecycle-design.md §7.4/R11) — see the contract's own docblock for the reasoning. */
    public function hasAnyForAccount(string $accountId, ?string $exceptOrderId = null): bool
    {
        return OrderModel::where('account_id', $accountId)
            ->where('status', '!=', OrderStatus::CANCELLED->value)
            ->when($exceptOrderId !== null, static fn ($query) => $query->where('id', '!=', $exceptOrderId))
            ->exists();
    }

    private function toDomainOrder(OrderModel $model): Order
    {
        return Order::reconstituteFromStorage(
            id: (string) $model->id,
            clientId: (string) $model->client_id,
            accountId: $model->account_id !== null ? (string) $model->account_id : null,
            transactionId: (string) $model->transaction_id,
            email: $model->email,
            currency: $model->currency,
            subtotal: Money::fromMinorUnits($model->subtotal_minor, $model->currency),
            discount: Money::fromMinorUnits($model->discount_minor, $model->currency),
            shipping: Money::fromMinorUnits((int) $model->shipping_minor, $model->currency),
            shippingMethodName: $model->shipping_method_name,
            shippingMethodCode: $model->shipping_method_code,
            total: Money::fromMinorUnits($model->total_minor, $model->currency),
            appliedPromotionCode: $model->applied_promotion_code,
            status: OrderStatus::from($model->status),
            placedAt: $model->placed_at,
            addressId: $model->address_id !== null ? (string) $model->address_id : null,
            deliveryType: OrderDeliveryType::from($model->delivery_type),
            recipientFirstName: $model->recipient_first_name,
            recipientLastName: $model->recipient_last_name,
            phone: $model->phone,
            country: $model->country,
            city: $model->city,
            postalCode: $model->postal_code,
            addressLine1: $model->address_line_1,
            addressLine2: $model->address_line_2,
            carrierCode: $model->carrier_code,
            pickupPointReference: $model->pickup_point_reference,
            settlement: $model->settlement,
            editRevision: (int) $model->edit_revision,
            shippingCourier: $model->shipping_courier,
            shippingDeliveryType: $model->shipping_delivery_type,
            shippingServiceCode: $model->shipping_service_code,
            pickupPointName: $model->pickup_point_name,
            pickupPointAddress: $model->pickup_point_address,
            pickupPointKind: $model->pickup_point_kind,
            region: $model->region,
            customerNote: $model->customer_note,
            termsAcceptedAt: $model->terms_accepted_at,
            termsVersion: $model->terms_version,
            confirmationRequested: $model->confirmation_requested === null ? null : (bool) $model->confirmation_requested,
            callBeforeShipping: $model->call_before_shipping === null ? null : (bool) $model->call_before_shipping,
            marketingConsent: $model->marketing_consent === null ? null : (bool) $model->marketing_consent,
            marketingConsentText: $model->marketing_consent_text,
            parcelWeightGrams: $model->parcel_weight_grams === null ? null : (int) $model->parcel_weight_grams,
            recipientEmail: $model->recipient_email,
            anonymisedAt: $model->anonymised_at === null ? null : DateTimeImmutable::createFromInterface($model->anonymised_at),
            trackingNumber: $model->tracking_number === null || $model->tracking_number === '' ? null : (string) $model->tracking_number,
            shippingPriceIsManual: (bool) $model->shipping_price_is_manual,
        );
    }
}
