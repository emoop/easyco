<?php

namespace App\Services\DeliveryChange;

use App\Couriers\CourierDirectory;
use App\Couriers\PickupPointChoice;
use App\Enums\OrderEventType;
use App\Hooks\AfterCommit;
use App\Hooks\HookEventContext;
use App\Orders\OrderDeliveryBalance;
use App\Orders\OrderPayments;
use App\Orders\PaymentMethodRules;
use App\Rules\StaffText;
use App\Services\Exceptions\PaymentReceiptUnreconciledException;
use App\Services\Exceptions\ShippingQuoteRefusedException;
use App\Services\Exceptions\StaleOrderEditException;
use App\Rules\PlainText;
use App\Services\MethodQuote;
use App\Services\MoneyInput;
use App\Services\OrderCurrentLinesResolver;
use App\Services\OrderDeliveryChange;
use App\Services\OrderEventRecorder;
use App\Services\OrderTrackingRecorder;
use App\Services\PaymentReceiptReader;
use App\Services\PendingPaymentReissuer;
use App\Services\PostalCodes;
use App\Services\PriceDisplayFormatter;
use App\Services\QuoteDestination;
use App\Services\ShippingQuoteService;
use App\Services\StaffPermissionPolicy;
use DateTimeImmutable;
use EasyCo\Address\Enums\AddressDeliveryType;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderDeliveryType;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Exceptions\OrderNotEditableException;
use EasyCo\Order\Order;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Payment;
use EasyCo\Payment\Registry\PaymentAvailabilityContext;
use EasyCo\Payment\Registry\PaymentMethodRegistry;
use EasyCo\Pricing\Money;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipping\Enums\ShippingDeliveryType;
use EasyCo\Staff\Enums\Permission;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE ONE PLACE AN ORDER'S DELIVERY IS CHANGED (order-delivery-edit-design.md §B, COUR-2c stage 3). Separate from OrderEditor: no lines, no
 * stock, no Transaction. The price is the computed one, or a manual one staff typed (stage 4a). A SETTLED payment is never touched: the
 * order's total moves and OrderDeliveryBalance says what is owed either way (stage 4b).
 *
 * plan() prices the destination BEFORE any lock (a carrier is never called under one). change() then runs one transaction: lock the order,
 * anonymised / revision / status gates, no live voucher, no issued invoice, reconciled receipts, the point, the previewed price, the payment
 * method, the two revise*() calls, the point row, the pending payment, one history row. Hooks fire after the commit.
 *
 * Who may open the dialog is the admin action's job. A manual price needs ORDER_DISCOUNT, and since SEC-4b (security review finding 9) the
 * service checks it ITSELF through StaffPermissionPolicy (fail-closed without an acting staff member): the caller's $mayOverridePrice can
 * only narrow that, never grant it.
 * It logs nothing: the history line holds personal data.
 */
final class OrderDeliveryChanger
{
    public const REASON_MAX_LENGTH = StaffText::REASON_MAX;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly PaymentRepository $payments,
        private readonly PaymentReceiptReader $receipts,
        private readonly PendingPaymentReissuer $reissuer,
        private readonly ShipmentRepository $shipments,
        private readonly ShippingQuoteService $quotes,
        private readonly OrderCurrentLinesResolver $currentLines,
        private readonly PickupPointChoice $points,
        private readonly CourierDirectory $couriers,
        private readonly PaymentMethodRegistry $paymentMethods,
        private readonly OrderEventRecorder $events,
        private readonly OrderTrackingRecorder $tracking,
        private readonly PriceDisplayFormatter $formatter,
        private readonly OrderDeliveryBalance $balance,
        private readonly StaffPermissionPolicy $staffPermissions,
        private readonly PaymentMethodRules $methodRules,
    ) {}

    // ---- what the page asks ------------------------------------------------------------------------------------------------------------------

    /** Why the delivery of this order cannot be changed now (a DeliveryChangeRefusedException code), or null. The same gates change() runs. */
    public function lockReason(string $orderId, OrderStatus $status, ?bool $unreconciled = null): ?string
    {
        if ($status === OrderStatus::SHIPPED || $status === OrderStatus::DELIVERED) {
            return DeliveryChangeRefusedException::SHIPPED;
        }

        if ($status !== OrderStatus::PLACED && $status !== OrderStatus::CONFIRMED) {
            return DeliveryChangeRefusedException::NOT_EDITABLE;
        }

        $live = $this->shipments->findLiveByOrderId($orderId);

        if ($live !== null) {
            return in_array($live->state(), [ShipmentState::UNKNOWN, ShipmentState::REQUESTING], true)
                ? DeliveryChangeRefusedException::VOUCHER_UNCLEAR
                : DeliveryChangeRefusedException::VOUCHER_LIVE;
        }

        $payments = $this->payments->findByOrderId($orderId);

        // The page already holds the receipts' sum and passes the answer; change() passes nothing and reads it here, under the lock.
        if ($unreconciled === null) {
            try {
                $this->receipts->assertReconciled($payments);
            } catch (PaymentReceiptUnreconciledException) {
                $unreconciled = true;
            }
        }

        return $unreconciled ? DeliveryChangeRefusedException::UNRECONCILED : null;
    }

    /** 'address' | 'office' | 'locker' — where the order goes now; null for a pick-up order whose kind nothing states. */
    public function currentKind(Order $order): ?string
    {
        if ($order->deliveryType() === OrderDeliveryType::STREET_ADDRESS) {
            return DeliveryChangeRequest::KIND_ADDRESS;
        }

        foreach ([$order->pickupPointKind(), DB::table('order_pickup_points')->where('order_id', $order->id())->value('kind'), $order->shippingDeliveryType()] as $kind) {
            if ($kind === DeliveryChangeRequest::KIND_OFFICE || $kind === DeliveryChangeRequest::KIND_LOCKER) {
                return $kind;
            }
        }

        return null;
    }

    /** Whether `$kind` is the order's present delivery kind. A pick-up order whose kind nothing states matches either pick-up kind. */
    public function isCurrentKind(Order $order, string $kind): bool
    {
        $current = $this->currentKind($order);

        return $current === null ? $kind !== DeliveryChangeRequest::KIND_ADDRESS : $kind === $current;
    }

    /** The settlement the order goes to: a pick-up order's settlement, a street order's city. */
    public static function currentSettlement(Order $order): ?string
    {
        return $order->deliveryType() === OrderDeliveryType::PICKUP_POINT ? $order->settlement() : $order->city();
    }

    /**
     * The methods checkout would offer for this destination and kind: available ones that serve it. Empty when no zone covers it.
     *
     * @return list<MethodQuote>
     */
    public function offeredMethods(Order $order, string $kind, ?string $country, ?string $settlement, ?string $postalCode): array
    {
        if ($this->blank($country) === null || $this->blank($settlement) === null) {
            return [];
        }

        $pickup = $kind !== DeliveryChangeRequest::KIND_ADDRESS;
        $destination = QuoteDestination::forAddress(
            $pickup ? AddressDeliveryType::PICKUP_POINT : AddressDeliveryType::STREET_ADDRESS,
            (string) $country,
            $settlement,
            $postalCode,
            $pickup ? ShippingDeliveryType::from($kind) : null,
        );

        try {
            $offers = $this->quotes->offersForOrder($order, $this->currentLines->resolve($order), $destination);
        } catch (ShippingQuoteRefusedException) {
            return [];
        }

        return array_values(array_filter($offers->methods, static fn (MethodQuote $quote): bool => $quote->isAvailable() && $quote->servesDestination !== false));
    }

    /**
     * The price of the requested delivery. Recalculated only when the method or the delivery kind changes; the same method and kind keep the
     * stored price. A recipient-only correction needs no offer at all (its method may since have been switched off).
     *
     * A manual price replaces the computed one, which stays in the plan beside it.
     *
     * @throws DeliveryChangeRefusedException no method for the destination, the chosen one is not offered, or the typed price is no amount
     */
    public function plan(Order $order, DeliveryChangeRequest $request): DeliveryChangePlan
    {
        $computed = $this->computedPlan($order, $request);

        if ($request->overridePrice === null) {
            return $computed;
        }

        $price = MoneyInput::parse($request->overridePrice, $order->currency())
            ?? throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::PRICE_INVALID);

        return new DeliveryChangePlan($price, $this->totalWith($order, $price), $computed->quote, $computed->shipping);
    }

    private function totalWith(Order $order, Money $shipping): Money
    {
        return $order->subtotal()->subtract($order->discount())->add($shipping);
    }

    private function computedPlan(Order $order, DeliveryChangeRequest $request): DeliveryChangePlan
    {
        $sameService = $this->sameService($order, $request);

        if ($sameService && ! $this->placeChanged($order, $request)) {
            return $request->recalculate
                ? $this->recalculatedPlan($order, $request)
                : new DeliveryChangePlan($order->shipping(), $order->total(), null);
        }

        if ($sameService && $request->recalculate) {
            return $this->recalculatedPlan($order, $request);
        }

        $offered = $this->offeredMethods($order, $request->kind, $request->country, $request->settlement, $request->isPickup() ? null : $request->postalCode);

        if ($offered === []) {
            throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::NO_METHOD);
        }

        foreach ($offered as $quote) {
            if ($quote->methodId === $request->methodId) {
                if ($sameService) {
                    return new DeliveryChangePlan($order->shipping(), $order->total(), null);
                }

                $shipping = Money::fromMinorUnits((int) $quote->amountMinor, $order->currency());

                return new DeliveryChangePlan($shipping, $this->totalWith($order, $shipping), $quote);
            }
        }

        throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::METHOD_REQUIRED);
    }

    /** Today's price of the order's OWN method and kind; its stored name, courier and codes stay. */
    private function recalculatedPlan(Order $order, DeliveryChangeRequest $request): DeliveryChangePlan
    {
        foreach ($this->offeredMethods($order, $request->kind, $request->country, $request->settlement, $request->isPickup() ? null : $request->postalCode) as $quote) {
            if ($quote->methodId === $order->shippingMethodCode()) {
                $shipping = Money::fromMinorUnits((int) $quote->amountMinor, $order->currency());

                return new DeliveryChangePlan($shipping, $this->totalWith($order, $shipping), null, recalculated: true);
            }
        }

        throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::NO_METHOD);
    }

    // ---- the change --------------------------------------------------------------------------------------------------------------------------

    /**
     * @param  int  $expectedShippingMinor  the delivery price the person saw before saving (the manual one, when there is one)
     * @param  bool  $mayOverridePrice  the caller's own answer (the dialog's); a manual price needs it AND ORDER_DISCOUNT held by the acting staff member (SEC-4b)
     *
     * @throws DeliveryChangeRefusedException
     * @throws StaleOrderEditException
     * @throws OrderNotEditableException an anonymised order
     * @throws InvalidArgumentException the domain refuses the delivery fields
     */
    public function change(string $orderId, int $expectedRevision, int $expectedShippingMinor, DeliveryChangeRequest $request, DateTimeImmutable $occurredAt, bool $mayOverridePrice = false): void
    {
        StaffText::note($request->note); // VAL-4b

        if (! in_array($request->kind, DeliveryChangeRequest::KINDS, true)) {
            throw new InvalidArgumentException('OrderDeliveryChanger: unknown delivery kind.');
        }

        if ($request->recalculate && $request->overridePrice !== null) {
            throw new InvalidArgumentException('OrderDeliveryChanger: a manual price and a recalculation cannot both be asked for.');
        }

        if ($request->overridePrice !== null) {
            $this->assertOverrideAllowed($request, $mayOverridePrice);
        }

        $read = $this->orders->findById($orderId) ?? throw new InvalidArgumentException('OrderDeliveryChanger: the order does not exist.');
        $this->assertPostalCode($read, $request);

        // The refusals that need no price come first, so a locked or stale order is told that and not "no method".
        $this->assertChangeable($read, $expectedRevision);
        $plan = $this->plan($read, $request);

        DB::transaction(function () use ($orderId, $expectedRevision, $expectedShippingMinor, $request, $occurredAt, $plan): void {
            $this->apply($orderId, $expectedRevision, $expectedShippingMinor, $request, $occurredAt, $plan);
        });
    }

    /**
     * VAL-3b: the postcode of a delivery to an address is judged by the one rule (PostalCodes::parse, in the request's country), whatever the caller: the dialog checks it as a field,
     * this is the door. A blank one passes (it was never required here), and so does the order's OWN postcode left as it is: an old order is not refused for what it already holds.
     * The postcode that is stored is the normal form.
     */
    private function assertPostalCode(Order $order, DeliveryChangeRequest $request): void
    {
        $postcode = $request->isPickup() ? null : $this->blank($request->postalCode);

        if ($postcode === null || $postcode === $order->postalCode()) {
            return;
        }

        if (! PostalCodes::isValid($postcode, $request->country)) {
            throw new InvalidArgumentException('OrderDeliveryChanger: the postal code is not valid for the country.');
        }
    }

    private function assertOverrideAllowed(DeliveryChangeRequest $request, bool $mayOverridePrice): void
    {
        if (! $mayOverridePrice || ! $this->staffPermissions->may(Permission::ORDER_DISCOUNT)) {
            throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::PRICE_NOT_ALLOWED);
        }

        $reason = $this->blank($request->overrideReason)
            ?? throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::PRICE_REASON_REQUIRED);

        $plain = true;
        (new PlainText)->validate('reason', $reason, static function () use (&$plain): void {
            $plain = false;
        });

        if (! $plain || mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            throw new InvalidArgumentException('OrderDeliveryChanger: the reason for the price is not plain text of at most '.self::REASON_MAX_LENGTH.' characters.');
        }
    }

    private function assertChangeable(Order $order, int $expectedRevision): void
    {
        if ($order->isAnonymised()) {
            throw OrderNotEditableException::becauseAnonymised($order->status());
        }

        if ($order->editRevision() !== $expectedRevision) {
            throw new StaleOrderEditException((string) $order->id(), $expectedRevision, $order->editRevision());
        }

        $locked = $this->lockReason((string) $order->id(), $order->status());

        if ($locked !== null) {
            throw DeliveryChangeRefusedException::because($locked);
        }
    }

    private function apply(string $orderId, int $expectedRevision, int $expectedShippingMinor, DeliveryChangeRequest $request, DateTimeImmutable $occurredAt, DeliveryChangePlan $plan): void
    {
        // 1-4: lock; anonymised, revision, status, live voucher (any status), settled payment, unreconciled receipt.
        $order = $this->orders->findByIdForUpdate($orderId) ?? throw new InvalidArgumentException('OrderDeliveryChanger: the order does not exist.');
        $this->assertChangeable($order, $expectedRevision);
        $this->assertNoIssuedInvoice($order);

        $sameService = $this->sameService($order, $request);

        // 5. The point, judged by our own tables.
        [$change, $newPoint, $keepRow] = $this->deliveryFor($order, $request, $sameService, $plan);

        // 6. The price the person saw.
        if ($plan->shipping->minorValue() !== $expectedShippingMinor) {
            throw DeliveryChangeRefusedException::priceChanged($plan->shipping);
        }

        $before = [
            'delivery' => $this->deliveryFacts($order),
            'destination' => $this->destinationFacts($order),
            'shipping' => $order->shipping(),
            'total' => $order->total(),
            'method' => $order->shippingMethodCode(),
            'carrier' => $order->carrierCode(),
            'courier' => $order->shippingCourier(),
            'kind' => $this->currentKind($order),
            'reference' => $order->pickupPointReference(),
            'line' => $this->describe($order),
            'recipient' => $order->recipientFullName(),
            'phone' => $order->phone(),
        ];

        $order->reviseDelivery(
            deliveryType: $change->deliveryType,
            recipientFirstName: $change->recipientFirstName,
            recipientLastName: $change->recipientLastName,
            phone: $change->phone,
            country: $change->country,
            city: $change->city,
            postalCode: $change->postalCode,
            addressLine1: $change->addressLine1,
            addressLine2: $change->addressLine2,
            carrierCode: $change->carrierCode,
            pickupPointReference: $change->pickupPointReference,
            settlement: $change->settlement,
            pickupPointName: $change->pickupPointName,
            pickupPointAddress: $change->pickupPointAddress,
            pickupPointKind: $change->pickupPointKind,
            region: $change->region,
        );

        if ($plan->quote !== null) {
            $order->reviseShipping($plan->shipping, $plan->quote->name, $plan->quote->methodId, $plan->quote->courier, $plan->quote->deliveryType, $plan->quote->serviceCode);
        } elseif ($plan->isOverride() || $plan->recalculated) {
            // The same method and kind: only the price moves, the method facts stay.
            $order->reviseShipping($plan->shipping, $order->shippingMethodName(), $order->shippingMethodCode(), $order->shippingCourier(), $order->shippingDeliveryType(), $order->shippingServiceCode());
        }

        // Recalculating a manual price that comes out the same still changes something: the mark goes.
        $unmarked = $plan->recalculated && $order->shippingPriceIsManual();

        $clearTracking = $request->clearTrackingNumber && $before['courier'] !== $order->shippingCourier();

        if ($this->deliveryFacts($order) === $before['delivery'] && $order->shipping()->equals($before['shipping'])
            && $order->shippingMethodCode() === $before['method'] && $newPoint === null && ! $clearTracking && ! $unmarked) {
            throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::NOTHING_CHANGED);
        }

        // 7. A pending payment's method must still be offered for the new delivery. With a SETTLED payment the money is already in, so that
        // no longer matters; the payment is never voided or reissued.
        $payments = $this->payments->findByOrderId($orderId);
        $settled = OrderDeliveryBalance::settledPayment($payments);
        // PAY-2: an unpaid online payment is never voided or charged again here: the total has to stay.
        $named = OrderPayments::named($payments);

        if ($settled === null && $named !== null && $this->methodRules->settledByProviderOnly($named->method())
            && ! $order->total()->equals($before['total'])) {
            throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::ONLINE_PAYMENT_UNPAID);
        }

        $pending = $settled === null ? $this->reissuer->currentPending($payments, $orderId) : null;
        $this->assertPaymentMethodAllows($pending?->method(), $order, $request->kind);

        // Nothing safe to reissue (never answered, or voided at a total of 0): a change of the total is refused.
        if ($settled === null && $pending === null && ! $order->total()->equals($before['total'])) {
            throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::PAYMENT_NOT_ANSWERED);
        }

        // 8. A manual price is marked; a recalculated one (asked for, or the method or kind changed) is not; otherwise the mark stays as it was.
        // VAL-4d: the mark is the aggregate's own (Order::markShippingPriceManual()), written by the SAME save as the rest, under the one edit_revision bump.
        if ($plan->isOverride() || $plan->recalculated || ! $sameService) {
            $order->markShippingPriceManual($plan->isOverride());
        }

        $order->bumpEditRevision();
        $this->orders->save($order);

        // 9. The point row follows the order.
        if (! $keepRow) {
            PickupPointChoice::forget($orderId);

            if ($newPoint !== null) {
                PickupPointChoice::store($orderId, $newPoint);
            }
        }

        // 10.
        if ($pending !== null && ! $pending->amount()->equals($order->total())) {
            if ($order->total()->isPositive()) {
                $this->reissuer->reissueFor($pending, $order->total(), $occurredAt);
            } else {
                $this->reissuer->voidOnly($pending, $occurredAt);
            }
        }

        if ($clearTracking) {
            $this->tracking->record($orderId, null, OrderTrackingRecorder::SOURCE_MANUAL, $occurredAt);
        }

        // 11.
        $event = $this->events->record(
            orderId: $orderId,
            type: OrderEventType::DELIVERY_CHANGED,
            fromStatus: null,
            toStatus: null,
            reason: $this->historyLine($order, $before, $request, $plan, $settled),
            transactionId: null,
            occurredAt: $occurredAt,
        );

        $summary = new DeliveryChangeSummary(
            orderId: $orderId,
            revision: $order->editRevision(),
            oldMethodCode: $before['method'],
            newMethodCode: $order->shippingMethodCode(),
            oldCarrierCode: $before['carrier'],
            newCarrierCode: $order->carrierCode(),
            oldKind: $before['kind'],
            newKind: $request->kind,
            oldPointRef: $before['reference'],
            newPointRef: $order->pickupPointReference(),
            oldShippingMinor: $before['shipping']->minorValue(),
            computedShippingMinor: ($plan->computed ?? $order->shipping())->minorValue(),
            newShippingMinor: $order->shipping()->minorValue(),
            oldTotalMinor: $before['total']->minorValue(),
            newTotalMinor: $order->total()->minorValue(),
            currency: $order->currency()->code(),
            priceOverridden: $plan->isOverride(),
            destinationChanged: $this->destinationFacts($order) !== $before['destination'],
        );

        AfterCommit::fire('order.delivery_changed', $order, $summary, HookEventContext::fromEvent($event));
        AfterCommit::fire('order.edited', $order, $order->editRevision());
    }

    /** No invoice is ever issued today (order-delivery-edit-design.md §0); the invoicing module fills this. */
    private function assertNoIssuedInvoice(Order $order): void {}

    /** Same method AND same kind: the stored price, method facts and courier code stay. */
    private function sameService(Order $order, DeliveryChangeRequest $request): bool
    {
        return $request->methodId === $order->shippingMethodCode() && $this->isCurrentKind($order, $request->kind);
    }

    private function placeChanged(Order $order, DeliveryChangeRequest $request): bool
    {
        return $this->blank($request->country) !== $order->country()
            || $this->blank($request->settlement) !== self::currentSettlement($order)
            || (! $request->isPickup() && $this->postcodeOf($request) !== $order->postalCode());
    }

    /**
     * @return array{0: OrderDeliveryChange, 1: ?array<string, mixed>, 2: bool} the new delivery, a new point snapshot, and whether the order's point row stays
     */
    private function deliveryFor(Order $order, DeliveryChangeRequest $request, bool $sameService, DeliveryChangePlan $plan): array
    {
        $recipient = [$request->recipientFirstName, $request->recipientLastName, $request->phone];
        $settlement = $this->blank($request->settlement);
        $courier = $plan->quote === null ? $order->shippingCourier() : $plan->quote->courier;
        $courierCode = $this->installedCode($courier);

        if (! $request->isPickup()) {
            return [new OrderDeliveryChange(
                OrderDeliveryType::STREET_ADDRESS, ...$recipient,
                country: $this->blank($request->country),
                city: $settlement,
                postalCode: $this->postcodeOf($request),
                addressLine1: $this->blank($request->addressLine1),
                addressLine2: $this->blank($request->addressLine2),
                // Open question 13: the integration code when the method's courier is an installed one, else none.
                carrierCode: $sameService ? $order->carrierCode() : $courierCode,
                region: $this->blank($request->region),
            ), null, false];
        }

        $integration = $this->points->pickerCarrier($request->methodId);
        $carrierCode = $sameService && $order->carrierCode() !== null
            ? $order->carrierCode()
            : ($integration ?? $courierCode ?? $this->blank($courier) ?? $plan->quote?->name ?? $order->shippingMethodName());
        $name = $address = $reference = $newPoint = null;
        $keepRow = false;

        if ($request->pointId === DeliveryChangeRequest::KEEP_POINT) {
            // The point the order has, even one that has closed since: only while the method, the kind and the place stand.
            if (! $sameService || $order->deliveryType() !== OrderDeliveryType::PICKUP_POINT || $order->pickupPointReference() === null || $settlement !== $order->settlement()) {
                throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::POINT_UNAVAILABLE);
            }

            $reference = $order->pickupPointReference();
            $name = $order->pickupPointName();
            $address = $order->pickupPointAddress();
            $keepRow = true;
        } elseif ($request->pointId !== null) {
            $newPoint = $integration === null || preg_match('/^\d{1,18}$/D', $request->pointId) !== 1
                ? null
                : $this->points->resolve($integration, $request->methodId, (int) $request->pointId, $request->kind);

            if ($newPoint === null) {
                throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::POINT_UNAVAILABLE);
            }

            $carrierCode = $newPoint['carrier_code'];
            $reference = $newPoint['external_ref'];
            $name = $newPoint['name'];
            $address = $newPoint['address_line'];
        } else {
            $address = $this->blank($request->describedPoint)
                ?? throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::POINT_REQUIRED);
        }

        return [new OrderDeliveryChange(
            OrderDeliveryType::PICKUP_POINT, ...$recipient,
            country: $this->blank($request->country),
            carrierCode: $carrierCode,
            pickupPointReference: $reference,
            settlement: $settlement,
            pickupPointAddress: $address,
            pickupPointName: $name,
            pickupPointKind: $request->kind,
        ), $newPoint, $keepRow];
    }

    private function installedCode(?string $courier): ?string
    {
        $code = $this->couriers->canonicalCode($this->blank($courier));

        return $code !== null && $this->couriers->descriptor($code) !== null ? $code : null;
    }

    private function assertPaymentMethodAllows(?string $method, Order $order, string $kind): void
    {
        $descriptor = $method === null ? null : $this->paymentMethods->find($method);

        if ($descriptor !== null && ! $descriptor->isAvailable(new PaymentAvailabilityContext($order->country(), $order->total()->currency()->code(), $order->total()->minorValue(), $kind))) {
            throw DeliveryChangeRefusedException::because(DeliveryChangeRefusedException::PAYMENT_METHOD_UNAVAILABLE);
        }
    }

    /** @return list<mixed> everything the delivery stores, for "did anything change" */
    private function deliveryFacts(Order $order): array
    {
        return [...$this->destinationFacts($order), $order->recipientFirstName(), $order->recipientLastName(), $order->phone()];
    }

    /** @return list<mixed> where the parcel goes */
    private function destinationFacts(Order $order): array
    {
        return [
            $order->deliveryType()->value, $order->country(), $order->city(), $order->postalCode(), $order->addressLine1(), $order->addressLine2(),
            $order->region(), $order->settlement(), $order->carrierCode(), $order->pickupPointReference(), $order->pickupPointAddress(),
            $order->pickupPointName(), $order->pickupPointKind(),
        ];
    }

    // ---- the history line (always Bulgarian, like the other stored history lines) -------------------------------------------------------------

    private function describe(Order $order): string
    {
        if ($order->deliveryType() === OrderDeliveryType::STREET_ADDRESS) {
            return implode(', ', array_filter([
                $order->shippingMethodName(),
                'адрес '.trim($order->postalCode().' '.$order->city()),
                $order->region(), $order->addressLine1(), $order->addressLine2(), $order->country(),
            ]));
        }

        $point = trim(($order->pickupPointName() !== null ? '«'.$order->pickupPointName().'»' : (string) $order->pickupPointAddress())
            .($order->pickupPointReference() !== null ? ' (№ '.$order->pickupPointReference().')' : ''));
        $kind = match ($order->pickupPointKind() ?? $order->shippingDeliveryType()) {
            'locker' => 'автомат',
            'office' => 'офис',
            default => 'пункт',
        };

        return implode(' · ', array_filter([
            $this->couriers->displayName($order->shippingCourier() ?? $order->carrierCode(), 'bg') ?? $order->shippingMethodName(),
            $kind.' '.$point,
            $order->settlement(),
        ]));
    }

    /** @param array<string, mixed> $before */
    private function historyLine(Order $order, array $before, DeliveryChangeRequest $request, DeliveryChangePlan $plan, ?Payment $settled): string
    {
        $money = fn (Money $amount): string => $this->formatter->format($amount->decimalValue(), $amount->currency());
        $lines = ['Доставка: '.$before['line'].' → '.$this->describe($order).'.'];

        if ($before['recipient'] !== $order->recipientFullName()) {
            $lines[] = 'Получател: '.$before['recipient'].' → '.$order->recipientFullName().'.';
        }

        if ($before['phone'] !== $order->phone()) {
            $lines[] = 'Телефон: '.$before['phone'].' → '.$order->phone().'.';
        }

        $manual = $plan->computed === null ? '' : ' (ръчно, изчислена '.$money($plan->computed).'; причина: '.$this->blank($request->overrideReason).')';
        $lines[] = 'Цена: '.$money($before['shipping']).' → '.$money($order->shipping()).$manual.'. Общо: '.$money($before['total']).' → '.$money($order->total()).'.';

        $balance = $settled === null ? null : $this->balance->against($settled, $order->total());

        if ($balance !== null) {
            $lines[] = $this->balance->sentence($balance, 'bg');
        }

        if ($this->blank($request->note) !== null) {
            $lines[] = 'Бележка: '.$this->blank($request->note);
        }

        return implode("\n", $lines);
    }

    /** The request's postcode in its stored (normal) form, or null when blank. */
    private function postcodeOf(DeliveryChangeRequest $request): ?string
    {
        $postcode = $this->blank($request->postalCode);

        return $postcode === null ? null : PostalCodes::normalised($postcode, $request->country);
    }

    private function blank(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }
}
