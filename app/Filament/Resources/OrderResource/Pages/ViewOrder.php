<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Couriers\WaybillRules;
use App\Filament\Resources\OrderResource;
use App\Shipments\RefusedField;
use App\Shipments\SenderProfile;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use App\Shipments\VoucherBlock;
use App\Shipments\VoucherMessages;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipments\Shipment;
use EasyCo\Staff\Enums\Permission;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;

/**
 * ViewRecord::authorizeAccess() already correctly calls
 * abort_unless(canView($record), 403) by default (confirmed against the
 * installed source — same established note as ProductResource\Pages\
 * ViewProduct/RoleResource\Pages\ViewRole) — no override needed here.
 *
 * SIX HEADER ACTIONS, AS OF order-lifecycle-design.md §10 stage 7c-2 (four
 * since stage 7b) — the page's still-read-only D1 posture (no
 * create/edit/delete, no form) gains its first real writes:
 * Confirm/Ship/Deliver/"Mark as received"/Cancel/"Record a return", each
 * an OrderResource::*Action() factory so the object is testable without
 * Livewire (the same reason ProductResource's own actions are static
 * methods there, not inlined here — see ViewProduct's identical note).
 * Every gate, every refusal and every success notification is that
 * factory's own job; this page stays the two-line adapter it always was
 * — §8.1's own wording, `return OrderResource::orderActions();`, exactly.
 */
class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    /** the page's own scope class: the type rule below applies to this page only */
    public function getPageClasses(): array
    {
        return ['ord-view'];
    }

    /**
     * ORD-PC: ONE STEP LARGER SMALL TEXT, on this page only. Filament's small sizes are the theme variables `--text-xs` and `--text-sm` (every `text-xs` / `text-sm`
     * utility AND every component rule that sets a small size reads them); a variable set on `.ord-view` changes them for the page's content and nowhere else:
     * text-xs (0.75rem) -> text-sm (0.875rem), text-sm (0.875rem) -> text-base (1rem), the line heights of the same step. Text that is already base or larger is untouched.
     * The few inline sizes of this page (OrderResource, OrderMatchesCard) were raised by the same 0.125rem in code. Registered once per request, for this page's scope only.
     */
    public function boot(): void
    {
        // once per application instance (a request), never process-wide: a long-lived process or a test process builds a fresh application each time
        if (app()->bound('order-view.type-step')) {
            return;
        }

        app()->instance('order-view.type-step', true);

        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            static fn (): HtmlString => new HtmlString('<style>.fi-page.ord-view{--text-xs:.875rem;--text-xs--line-height:calc(1.25 / .875);--text-sm:1rem;--text-sm--line-height:1.5}</style>'),
            scopes: static::class,
        );
    }

    protected function getHeaderActions(): array
    {
        return OrderResource::orderActions();
    }

    // ---- COUR-3a.5: the block «Товарителница / ваучер» (the view is resources/views/filament/orders/voucher-block.blade.php) -----------------------------------
    // The page only forwards to ShipmentService and shows what it answers. Every method re-checks ORDER_MANAGE itself: a hidden button is not a lock.

    /** The size the person picked in the create form (the courier's own code); null until one is picked. There is no default. */
    public ?string $voucherSize = null;

    /** X3: the values of a courier's own panel (a module's), as the form holds them; handed to that courier's assembler. Empty for BOX NOW. */
    public array $voucherInput = [];

    /** @var array{applies: bool, block: array<string, mixed>, panelHtml: ?string, defaults: array<string, string|int|bool>}|null the block's data and a module panel's HTML, built once per render by render() */
    protected ?array $voucherPrepared = null;

    /** VAL-2d: the field of the module's panel the last refusal named (and the panel binds), marked `aria-invalid` in this request's render. Not kept between requests. */
    protected ?RefusedField $voucherInvalidField = null;

    /**
     * COUR-4c.2: the order's live waybill, looked up ONCE per request for everything the page draws (the section, the block, the manual and edit actions, the page's
     * own methods). Protected, so it never outlives the request; forgotten after every write (forgetLiveShipment). The server's refusals do not use it.
     *
     * @var array{0: ?Shipment}|null
     */
    protected ?array $liveShipmentRead = null;

    public function liveShipment(): ?Shipment
    {
        $this->liveShipmentRead ??= [app(ShipmentRepository::class)->findLiveByOrderId((string) $this->record->id)];

        return $this->liveShipmentRead[0];
    }

    /** After a create, cancel, look-up or status change: the lookup AND the block already built from it are read again (the one place that forgets both). */
    public function forgetLiveShipment(): void
    {
        $this->liveShipmentRead = null;
        $this->voucherPrepared = null;
    }

    /**
     * A module's panel is drawn HERE, before the page's own view starts to render, never from inside it: a panel view that throws then cannot leave the page's
     * own render half-unwound (MOD-5 / A4). The page's view reads the result through voucherBlockData().
     */
    public function render(): View
    {
        $this->voucherPrepared = null;
        $this->seedVoucherInput($this->voucherBlockData()['defaults']);

        return parent::render();
    }

    /**
     * `applies`: whether the block is shown for this order at all (asked ONCE per render, by the page's section too); the data and the panel are built only then, so
     * an order without a block costs no extra query.
     *
     * @return array{applies: bool, block: array<string, mixed>, panelHtml: ?string, defaults: array<string, string|int|bool>}
     */
    public function voucherBlockData(): array
    {
        if ($this->voucherPrepared !== null) {
            return $this->voucherPrepared;
        }

        $blocks = app(VoucherBlock::class);
        $id = (string) $this->record->id;

        return $this->voucherPrepared = $blocks->appliesTo($this->record->carrier_code, $this->record->delivery_type, $id, $this->liveShipment(...))
            ? ['applies' => true] + $blocks->forOrderWithPanel($id, $this->record->carrier_code, (string) $this->record->status, $this->voucherInvalidField)
            : ['applies' => false, 'block' => [], 'panelHtml' => null, 'defaults' => []];
    }

    /**
     * VAL-2d: the defaults a module declared for its panel fields (already checked by PanelDefaults) go into `voucherInput` for the keys that are STILL UNSET: a value the
     * person chose (even an empty one) is never overwritten, on a re-render or after a refused create. The core seeds, it does not vouch: the assembler validates all.
     *
     * @param  array<string, string|int|bool>  $defaults
     */
    private function seedVoucherInput(array $defaults): void
    {
        foreach ($defaults as $key => $value) {
            if (! array_key_exists($key, $this->voucherInput)) {
                $this->voucherInput[$key] = $value;
            }
        }
    }

    /**
     * VAL-2d: a refusal's named field stays only when the panel the page drew really binds that key; otherwise the refusal is shown as its code says (logged by reason).
     */
    private function boundRefusal(ShipmentResult $result): ShipmentResult
    {
        if (! $result->isRefused() || $result->field === null) {
            return $result;
        }

        if ($result->field->isBoundIn($this->voucherBlockData()['panelHtml'])) {
            return $result;
        }

        Log::warning('Shipment refusal field ignored.', ['reason' => 'key_not_bound']);

        return $result->withField(null);
    }

    private function authorizeVoucher(): void
    {
        abort_unless(OrderResource::staffHasPermission(Permission::ORDER_MANAGE), 403);
    }

    private function staffId(): ?int
    {
        $id = Filament::auth()->id();

        return is_numeric($id) ? (int) $id : null;
    }

    /** The courier a NEW waybill would be made with, or null (WaybillRules). */
    private function newVoucherCourier(): ?string
    {
        return app(WaybillRules::class)->newWaybillCourier($this->record->carrier_code);
    }

    /** The courier the block speaks of: the live waybill's own (COUR-4c), else the one a new one would be made with. */
    private function voucherCourier(): ?string
    {
        return $this->liveShipment()?->carrierCode() ?? $this->newVoucherCourier();
    }

    private function voucherNotify(ShipmentResult $result): void
    {
        $good = in_array($result->kind, [ShipmentResult::CREATED, ShipmentResult::CANCELLED, ShipmentResult::ALREADY_CANCELLED], true);
        $notice = Notification::make()->title(VoucherMessages::forResult($result, $result->shipment?->carrierCode() ?? $this->voucherCourier()));

        match (true) {
            $good => $notice->success(),
            VoucherMessages::isFriendly($result) || $result->kind === ShipmentResult::CANCEL_PENDING || $result->kind === ShipmentResult::UNKNOWN => $notice->warning(),
            default => $notice->danger(),
        };

        $notice->send();
    }

    public function createVoucher(): void
    {
        $this->authorizeVoucher();

        // SEC-5d: a button on the page is not a lock. The call is allowed only where the page itself would show the create form: the block applies to THIS order
        // (VoucherBlock::appliesTo: a street-address order only where a module opened it, ModulePoints::ADDRESS_ORDERS) AND the form is offered (`showForm`: the order is
        // confirmed, its payment allows shipping, nothing live on it). Anything else is refused with nothing written, whoever sent the request.
        $blocks = app(VoucherBlock::class);
        $id = (string) $this->record->id;
        $courier = $blocks->appliesTo($this->record->carrier_code, $this->record->delivery_type, $id, $this->liveShipment(...)) ? $this->newVoucherCourier() : null;
        $blockData = $courier === null ? null : $blocks->forOrder($id, $this->record->carrier_code, (string) $this->record->status);

        if ($courier === null || $blockData === null) {
            $this->voucherNotify(ShipmentResult::refused(ShipmentResult::REFUSAL_COURIER_NOT_READY));

            return;
        }

        if (! $blockData['showForm'] && $blockData['why'] !== 'sender_missing') {
            $this->voucherNotify(ShipmentResult::refused(match ($blockData['why']) {
                null => ShipmentResult::REFUSAL_ALREADY_LIVE,
                ShipmentResult::REFUSAL_BANK_TRANSFER_UNPAID => ShipmentResult::REFUSAL_BANK_TRANSFER_UNPAID,
                ShipmentResult::REFUSAL_ONLINE_PAYMENT_UNPAID => ShipmentResult::REFUSAL_ONLINE_PAYMENT_UNPAID,
                default => ShipmentResult::REFUSAL_ORDER_NOT_CONFIRMED,
            }));

            return;
        }

        // The size is the person's choice: none is assumed. A value that is not one of the courier's sizes is the same as none.
        $hasPanel = ($blockData['panel'] ?? null) !== null;

        if (! $hasPanel && ($this->voucherSize === null || ! in_array($this->voucherSize, $blockData['sizes'], true))) {
            Notification::make()->title(VoucherMessages::reason('size_missing', $courier))->warning()->send();

            return;
        }

        $sender = app(SenderProfile::class)->for($courier);

        if ($sender['missing'] !== []) {
            Notification::make()->title(VoucherMessages::reason('sender_missing', $courier))->warning()->send();

            return;
        }

        $this->voucherInvalidField = null;
        $result = app(ShipmentService::class)->create((string) $this->record->id, $courier, $hasPanel ? '' : (string) $this->voucherSize, $sender['originRef'], $sender['sender'], $this->staffId(), $hasPanel ? $this->voucherInput : []);
        $result = $this->boundRefusal($result);
        $this->voucherInvalidField = $result->isRefused() ? $result->field : null;

        $this->afterVoucherCall();

        if ($result->kind === ShipmentResult::CREATED) {
            $this->voucherSize = null;
            $this->voucherInput = [];
        }

        $this->voucherNotify($result);
    }

    /** «Провери при BOX NOW»: ONE lookup for an unknown (or a `requesting` that is old enough) voucher. */
    public function resolveVoucherAction(): Action
    {
        return Action::make('resolveVoucher')
            ->label(fn (): string => VoucherMessages::text('shipments.block.resolve', $this->voucherCourier()))
            ->size('sm')
            ->color('gray')
            ->visible(fn (): bool => OrderResource::staffHasPermission(Permission::ORDER_MANAGE))
            ->action(function (): void {
                $this->authorizeVoucher();

                $shipment = $this->liveShipment();

                if ($shipment === null) {
                    $this->voucherNotify(ShipmentResult::refused(ShipmentResult::REFUSAL_SHIPMENT_NOT_FOUND));

                    return;
                }

                if ($this->voucherRefusedAsUnavailable($shipment)) {
                    return;
                }

                $result = app(ShipmentService::class)->resolveUnknown((string) $shipment->id(), $this->staffId());
                $this->afterVoucherCall();
                $this->voucherNotify($result);
            });
    }

    /** «Анулирай ваучера» with a confirm modal; for a `cancel_requested` voucher the same call asks the courier again. */
    public function cancelVoucherAction(): Action
    {
        return Action::make('cancelVoucher')
            ->label(fn (): string => __($this->liveShipment()?->state() === ShipmentState::CANCEL_REQUESTED ? 'shipments.block.cancel_again' : 'shipments.block.cancel'))
            ->size('sm')
            ->color('danger')
            ->outlined()
            ->requiresConfirmation()
            ->modalHeading(fn (): string => __('shipments.block.cancel_heading'))
            ->modalDescription(fn (): string => VoucherMessages::text('shipments.block.cancel_description', $this->voucherCourier()))
            ->modalSubmitActionLabel(fn (): string => __('shipments.block.cancel_submit'))
            ->modalCancelActionLabel(fn (): string => __('orders.modal.close'))
            ->visible(fn (): bool => OrderResource::staffHasPermission(Permission::ORDER_MANAGE))
            ->action(function (): void {
                $this->authorizeVoucher();

                $shipment = $this->liveShipment();

                if ($shipment === null) {
                    $this->voucherNotify(ShipmentResult::refused(ShipmentResult::REFUSAL_SHIPMENT_NOT_FOUND));

                    return;
                }

                if ($this->voucherRefusedAsUnavailable($shipment)) {
                    return;
                }

                $result = app(ShipmentService::class)->cancel((string) $shipment->id(), $this->staffId());
                $this->afterVoucherCall();
                $this->voucherNotify($result);
            });
    }

    /** COUR-4c.1: a stale tab may still call an action whose button is gone: refused here, in the words the block says why (WaybillRules). */
    private function voucherRefusedAsUnavailable(Shipment $shipment): bool
    {
        $reason = app(WaybillRules::class)->unavailableReason($shipment->carrierCode());

        if ($reason === null) {
            return false;
        }

        Notification::make()->title(VoucherMessages::text('shipments.block.unavailable.'.$reason, $shipment->carrierCode()))->warning()->send();

        return true;
    }

    /** The order's own values (the tracking number) may have changed under the page: read them again. */
    private function afterVoucherCall(): void
    {
        $this->forgetLiveShipment();
        $this->record->refresh();
    }
}
