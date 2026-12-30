<?php

namespace App\Shipments;

use App\Couriers\CourierDirectory;
use App\Couriers\WaybillRules;
use App\Filament\Support\OrderPageDate;
use App\Modules\ModulePanelSanitizer;
use App\Services\OrderStatusChanger;
use App\Services\OrderTrackingRecorder;
use App\Services\PhoneNumbers;
use App\Settings\StoreTimezone;
use Closure;
use DateTimeImmutable;
use EasyCo\Modules\ModulePoints;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderDeliveryType;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Contracts\ParcelSizes;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;

/**
 * What the admin order page's block «Товарителница / ваучер» shows (COUR-3a.5), as plain data. It READS the shipments aggregate and the settings; it decides
 * nothing the service decides: the state is the aggregate's `state()`, «може ли да се създаде» is the service's own status rule (ShipmentService::statusAllowsVoucher: confirmed) and «няма жив ваучер» (the service
 * still refuses everything else), and the amount to collect is the assembler's own `codMinor()`. No page, no Livewire, no HTML here.
 *
 * NO PERSONAL DATA ENDS UP IN THE HISTORY: a row is a time, a closed event name and a closed source. The recipient's name and phone are returned for the
 * create form only (they are the order's own data, shown to the person who may edit the order).
 */
final class VoucherBlock
{
    /** The states the block draws (the aggregate's six, with a `requesting` that is old enough to be recovered told apart). */
    public const STATE_NONE = 'none';

    public const STATE_REQUESTING = 'requesting';

    public const STATE_REQUESTING_STALE = 'requesting_stale';

    /**
     * SEC-5d: the only keys of the block a module's panel receives: ids, the state, the closed facts of the create form and the PLACE the parcel goes to (no person's data).
     * VAL-2b (module_api 1.7): `parcelWeightGrams`, the order's own parcel weight (not personal data).
     */
    public const PANEL_KEYS = ['orderId', 'courier', 'courierName', 'state', 'attempt', 'showForm', 'sizes', 'collect', 'destination', 'parcelWeightGrams'];

    public function __construct(
        private readonly WaybillRules $rules,
        private readonly ShipmentRepository $shipments,
        private readonly OrderRepository $orders,
        private readonly ShipmentRequestAssembler $assembler,
        private readonly SenderProfile $sender,
        private readonly Container $container,
        /** X3: where a courier's own panel is declared; null = the container's. */
        private readonly ?ModulePoints $points = null,
    ) {}

    /**
     * Whether the block is shown for this order at all. COUR-4c: a LIVE waybill is always shown (to print, look up or cancel it), whatever the courier's mode, the
     * order's courier or the delivery type. Otherwise only where a new one may be created (WaybillRules), and for a street address only where a module opened it.
     * The order page's section and the page's data both ask THIS, so nothing is built for an order without a block.
     */
    public function appliesTo(?string $storedCourier, ?string $deliveryType, string $orderId, ?Closure $liveShipment = null): bool
    {
        if (($liveShipment === null ? $this->shipments->findLiveByOrderId($orderId) : $liveShipment()) !== null) {
            return true;
        }

        $code = $this->rules->newWaybillCourier($storedCourier);

        return $code !== null && ($deliveryType !== OrderDeliveryType::STREET_ADDRESS->value || $this->addressCapable($code));
    }

    /**
     * module_api 1.4: a booted module declared an assembler for this courier that builds address waybills too (ModulePoints::ADDRESS_ORDERS), and both points are
     * usable now (module active, feature licensed). Nothing else makes a street-address order offer a new voucher: BOX NOW and every courier without such a module
     * are as before.
     */
    private function addressCapable(string $code): bool
    {
        return $this->points !== null
            && $this->points->usable(ModulePoints::ASSEMBLER, $code)
            && $this->points->usable(ModulePoints::ADDRESS_ORDERS, $code);
    }

    /**
     * @return array<string, mixed>|null null = the block does not apply to this order
     */
    public function forOrder(string $orderId, ?string $storedCourier, string $orderStatus): ?array
    {
        $all = $this->shipments->findByOrderId($orderId);
        $latest = $all === [] ? null : $all[array_key_last($all)];
        $live = $latest !== null && $latest->isLive() ? $latest : null;
        $newCourier = $this->rules->newWaybillCourier($storedCourier);
        // COUR-4c: an existing waybill speaks with the courier stored on the SHIPMENT, not with the order's current one.
        $code = $live?->carrierCode() ?? $newCourier;

        if ($code === null) {
            return null;
        }

        $state = $this->stateOf($latest);
        $confirmed = ShipmentService::statusAllowsVoucher(OrderStatus::tryFrom($orderStatus)); // the service's own rule (VAL-2a), not a copy of it
        $isFree = $live === null;
        $senderData = $isFree ? $this->sender->for($code) : ['missing' => []];

        // The create form is for an order that may get a voucher: confirmed, its payment allows shipping, and nothing live. Everything else says why not.
        $why = null;

        if ($isFree && ! $confirmed) {
            $why = $orderStatus === OrderStatus::SHIPPED->value ? 'status_shipped' : 'status_other';
        } elseif ($isFree && ($unpaid = $this->container->make(OrderStatusChanger::class)->shippingPaymentRefusal($orderId)) !== null) {
            // VAL-2a.1: the service's own payment rule (R9: an unpaid bank or online order gets no voucher); the service still refuses it too
            $why = ShipmentResult::refusalForPayment($unpaid);
        } elseif ($isFree && $senderData['missing'] !== []) {
            $why = 'sender_missing';
        }

        $showForm = $isFree && $why === null;
        $unavailable = $live === null ? null : $this->rules->unavailableReason($code);

        return [
            // module_api 1.3: what a module's panel may read: the order's id and a read-only destination (never a phone or an e-mail)
            'orderId' => $orderId,
            'destination' => $showForm ? $this->destination($orderId) : null,
            // module_api 1.7: the order's parcel weight in grams, or null = the order has none (the module decides what to do; the core's "unknown weight" default is the core assembler's alone)
            'parcelWeightGrams' => $showForm ? $this->orders->findById($orderId)?->parcelWeightGrams() : null,
            'courier' => $code,
            'courierName' => CourierDirectory::label($code),
            'state' => $state,
            'attempt' => $latest?->attempt(),
            'shipment' => $latest === null ? null : $this->shipmentFacts($latest),
            'showForm' => $showForm,
            'why' => $why,
            'unavailable' => $unavailable,
            // COUR-4c.1: the manual number action is hidden; the block says to cancel first (only where the action would otherwise be offered)
            'manualLocked' => $live !== null && OrderTrackingRecorder::allowsSetIn($orderStatus) && $this->rules->manualNumberLocked($orderId, static fn (): Shipment => $live),
            'senderMissing' => $senderData['missing'],
            'sizes' => $this->sizes($code),
            'panel' => $this->panel($code),
            'recipient' => ($isFree && $confirmed) || $state === ShipmentState::CREATED->value ? $this->recipient($orderId) : null,
            'collect' => $isFree && $confirmed ? $this->collect($orderId) : null,
            'history' => $this->history($all),
        ];
    }

    /**
     * Where the parcel goes, for a panel to SHOW: an office or locker (its name, its code and its address line: the PLACE'S, public) or, for a street-address order, only
     * the kind `address`. SEC-5d: no name of a person, no phone, no e-mail and no delivery address of a person ever reaches a module's panel.
     *
     * @return array{kind: string, name: ?string, code: ?string, address: ?string}|null
     */
    private function destination(string $orderId): ?array
    {
        $order = $this->orders->findById($orderId);

        if ($order === null) {
            return null;
        }

        if ($order->deliveryType() === OrderDeliveryType::PICKUP_POINT) {
            return ['kind' => 'pickup_point', 'name' => $order->pickupPointName(), 'code' => $order->pickupPointReference(), 'address' => $order->pickupPointAddress()];
        }

        return ['kind' => 'address', 'name' => null, 'code' => null, 'address' => null];
    }

    private function stateOf(?Shipment $shipment): string
    {
        if ($shipment === null) {
            return self::STATE_NONE;
        }

        if ($shipment->state() === ShipmentState::REQUESTING) {
            $since = $shipment->updatedAt() ?? $shipment->createdAt();
            $stale = $since !== null && DateTimeImmutable::createFromInterface(now()) >= $since->modify('+'.ShipmentService::REQUESTING_STALE_AFTER_SECONDS.' seconds');

            return $stale ? self::STATE_REQUESTING_STALE : self::STATE_REQUESTING;
        }

        return $shipment->state()->value;
    }

    /** @return array<string, mixed> ids, the number, the size, the amount and the closed error code: nothing personal */
    private function shipmentFacts(Shipment $shipment): array
    {
        $sizes = $shipment->options()['size_codes'] ?? [];

        return [
            'id' => (string) $shipment->id(),
            'courier' => $shipment->carrierCode(),
            'tracking' => $shipment->trackingNumber(),
            'parcels' => array_values(array_filter(array_map(static fn ($parcel): ?string => $parcel->externalParcelId, $shipment->parcels()))),
            'size' => is_array($sizes) && $sizes !== [] ? (string) $sizes[0] : null,
            'codMinor' => $shipment->codMinor(),
            'currency' => $shipment->currency(),
            'errorCode' => $shipment->errorCode(),
        ];
    }

    /**
     * X3: the NAME of the Blade view a courier's own panel is drawn with, in place of the size buttons, or null (the core's size buttons, BOX NOW). Only a panel a
     * booted module declared and that is usable now (the licence of creating a waybill) counts; a name that is not a view is not used.
     */
    private function panel(string $code): ?string
    {
        $points = $this->points ?? $this->container->make(ModulePoints::class);

        if (! $points->usable(ModulePoints::PANEL, $code)) {
            return null;
        }

        try {
            $key = CarrierRegistration::panelKey($code);
            $view = $this->container->bound($key) ? $this->container->make($key) : null;

            return is_string($view) && $view !== '' && view()->exists($view) ? $view : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The block's data and, when a module's panel applies, its HTML: both built in ONE place, to be called BEFORE the page that shows them starts rendering
     * (ViewOrder::render()). `block` is [] when the block does not apply.
     *
     * VAL-2d: `defaults` are the checked default values the courier's module declared for its panel fields (PanelDefaults), only while the panel is really drawn;
     * `$invalidField` is the `voucherInput` key a refusal has just named: its fields in the panel carry `aria-invalid="true"`.
     *
     * @return array{block: array<string, mixed>, panelHtml: ?string, defaults: array<string, string|int|bool>}
     */
    public function forOrderWithPanel(string $orderId, ?string $storedCourier, string $orderStatus, ?RefusedField $invalidField = null): array
    {
        $block = $this->forOrder($orderId, $storedCourier, $orderStatus) ?? [];
        $view = $block['panel'] ?? null;

        // VAL-2a: a panel is drawn only where the create form is (an order that may not get a waybill has no panel; the page would not print it, so the module's view is not run for it either)
        $html = is_string($view) && ($block['showForm'] ?? false) === true ? $this->renderPanel($view, ['block' => $this->panelData($block), 'courier' => $block['courier']]) : null;

        return [
            'block' => $block,
            'panelHtml' => $html !== null && $invalidField !== null ? $invalidField->markIn($html) : $html,
            'defaults' => $html === null ? [] : $this->panelDefaults((string) $block['courier']),
        ];
    }

    /**
     * VAL-2d: what the courier's module declared as defaults for its panel fields, after PanelDefaults checked them. A declaration that throws is no declaration (logged
     * by class); the panel and the page go on.
     *
     * @return array<string, string|int|bool>
     */
    public function panelDefaults(string $code): array
    {
        try {
            $key = CarrierRegistration::panelDefaultsKey($code);

            return $this->container->bound($key) ? PanelDefaults::from($this->container->make($key)) : [];
        } catch (\Throwable $e) {
            Log::warning('Panel defaults ignored.', ['reason' => 'declaration_threw', 'exception' => $e::class]);

            return [];
        }
    }

    /**
     * SEC-5d: what a MODULE'S panel may read of the block: an allow-list, never the block itself. The recipient (name, phone), the sender profile, the shipment and the
     * history stay in the core's own view. The final list is in module-api.md §8.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    public function panelData(array $block): array
    {
        return array_intersect_key($block, array_flip(self::PANEL_KEYS));
    }

    /**
     * Draws a module's panel to HTML, or null when it fails: the order page never breaks because of a module's view (the size buttons are drawn instead; the
     * failure is logged). Called while no other view is rendering, so a throwing view has nothing half-drawn to leave behind.
     *
     * SEC-5d: the HTML is printed unescaped by the page, so it is rebuilt through the panel profile of the core's sanitiser first (ModulePanelSanitizer: a form's
     * fields bound to `voucherInput.*` survive; scripts, handlers, styles and every other binding do not). A panel whose HTML is nothing after it is no panel.
     *
     * @param  array<string, mixed>  $data
     */
    public function renderPanel(string $view, array $data): ?string
    {
        try {
            $html = ModulePanelSanitizer::clean(view($view, $data)->render());

            return $html === '' ? null : $html;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @return list<string> */
    private function sizes(string $code): array
    {
        $key = CarrierRegistration::sizesKey($code);
        $provider = $this->container->bound($key) ? $this->container->make($key) : null;

        return $provider instanceof ParcelSizes ? $provider->sizeCodes() : [];
    }

    /**
     * The recipient the voucher will use, exactly as the assembler reads it (the order's own name and phone). The phone is checked with the same parser:
     * a number that is not a valid mobile is shown with its warning, and the service refuses it as `phone_invalid` anyway.
     *
     * @return array{name: string, phone: string, phoneValid: bool}|null
     */
    private function recipient(string $orderId): ?array
    {
        $order = $this->orders->findById($orderId);

        if ($order === null) {
            return null;
        }

        $parsed = PhoneNumbers::parse($order->phone(), $order->country());

        return [
            'name' => $order->recipientFullName(),
            'phone' => $parsed !== null ? PhoneNumbers::formatForDisplay($parsed->e164(), $order->country()) : $order->phone(),
            'phoneValid' => $parsed !== null && ! $parsed->isFixedLine(),
        ];
    }

    /**
     * The amount to collect on delivery: the assembler's own rule, not a second calculation.
     *
     * @return array{kind: string, minor: ?int, currency: ?string}
     */
    private function collect(string $orderId): array
    {
        try {
            $minor = $this->assembler->codMinor($orderId);
        } catch (ShipmentRefusedException) {
            // PAY-2: an order the shipping rule holds back for its money says it is not paid; anything else is unclear.
            $unpaid = $this->container->make(OrderStatusChanger::class)->shippingPaymentRefusal($orderId) !== null;

            return ['kind' => $unpaid ? 'unpaid' : 'unclear', 'minor' => null, 'currency' => null];
        }

        $order = $this->orders->findById($orderId);

        return $minor === null
            ? ['kind' => 'prepaid', 'minor' => null, 'currency' => null]
            : ['kind' => 'cod', 'minor' => $minor, 'currency' => $order?->currency()->code()];
    }

    /**
     * Time, event, source: newest first. The event's free `detail` is NOT shown (it is for the journal).
     *
     * @param  list<Shipment>  $all
     * @return list<array{when: string, event: string, source: string, attempt: int}>
     */
    private function history(array $all): array
    {
        $zone = app(StoreTimezone::class)->zone();
        $rows = [];

        foreach ($all as $shipment) {
            foreach ($shipment->recordedEvents() as $event) {
                $rows[] = [
                    'at' => $event->occurredAt,
                    'when' => $event->occurredAt->setTimezone($zone)->format(OrderPageDate::DATE_TIME),
                    'event' => $event->transition->value,
                    'source' => $event->source->value,
                    'attempt' => $shipment->attempt(),
                ];
            }
        }

        $rows = array_reverse($rows); // equal times: the later move first
        usort($rows, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return array_map(static fn (array $row): array => ['when' => $row['when'], 'event' => $row['event'], 'source' => $row['source'], 'attempt' => $row['attempt']], $rows);
    }
}
