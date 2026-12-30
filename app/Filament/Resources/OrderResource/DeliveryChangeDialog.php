<?php

namespace App\Filament\Resources\OrderResource;

use App\Couriers\CourierDirectory;
use App\Couriers\PickupPointChoice;
use App\Couriers\PickupPointLists;
use App\Filament\Resources\OrderResource;
use App\Filament\Support\HelpLink;
use App\Orders\OrderDeliveryBalance;
use App\Orders\OrderPayments;
use App\Orders\PaymentMethodRules;
use App\Rules\KnownCountryCode;
use App\Rules\PlainMultilineText;
use App\Rules\PlainText;
use App\Rules\StaffText;
use App\Rules\ValidPhone;
use App\Rules\ValidPostalCode;
use App\Services\DeliveryChange\DeliveryChangeRefusedException;
use App\Services\DeliveryChange\DeliveryChangeRequest;
use App\Services\DeliveryChange\OrderDeliveryChanger;
use App\Services\Exceptions\StaleOrderEditException;
use App\Services\MethodQuote;
use App\Services\MoneyInput;
use App\Services\PhoneNumbers;
use App\Services\PriceDisplayFormatter;
use App\Settings\CountryNames;
use App\Settings\StoreLocale;
use App\Support\BgPostcodes;
use App\Support\BgRegions;
use Closure;
use DateTimeImmutable;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Exceptions\OrderNotEditableException;
use EasyCo\Order\Order;
use EasyCo\Order\Persistence\Eloquent\OrderModel;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Staff\Enums\Permission;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use WeakMap;

/**
 * «Промени доставката» (order-delivery-edit-design.md §A, COUR-2c stage 3): the dialog on the order page's delivery card. It only collects a
 * DeliveryChangeRequest and shows what it would do; every rule is OrderDeliveryChanger's, and the offices and lockers come from the same
 * PickupPointLists the checkout reads. No map.
 */
final class DeliveryChangeDialog
{
    private const SETTLEMENT_TEXT = 't:';

    /** @var ?WeakMap<OrderModel, array{0: ?string}> the lock of a record, worked out once per page render */
    private static ?WeakMap $locks = null;

    public static function action(): Action
    {
        return Action::make('change_delivery')
            ->label(__('orders.delivery_change.action'))
            ->icon('heroicon-o-truck')
            ->color('gray')
            ->modalHeading(fn (OrderModel $record): string => __('orders.delivery_change.heading', ['id' => $record->id]))
            ->modalSubmitActionLabel(__('orders.delivery_change.submit'))
            ->modalCancelActionLabel(__('orders.modal.close'))
            ->modalWidth('3xl')
            ->visible(fn (OrderModel $record): bool => self::offered($record))
            ->disabled(fn (OrderModel $record): bool => self::lock($record) !== null)
            ->tooltip(fn (OrderModel $record): ?string => self::lockText($record))
            ->fillForm(fn (OrderModel $record): array => self::currentState($record))
            ->schema(fn (OrderModel $record): array => HelpLink::append(self::schema($record), 'change_delivery'))
            ->action(fn (array $data, OrderModel $record, $livewire, Action $action) => self::submit($data, $record, $livewire, $action));
    }

    /** Hidden for cancelled, refunded and anonymised orders, and without ORDER_MANAGE. */
    public static function offered(OrderModel $record): bool
    {
        return OrderResource::staffHasPermission(Permission::ORDER_MANAGE)
            && $record->anonymised_at === null
            && in_array($record->status, [OrderStatus::PLACED->value, OrderStatus::CONFIRMED->value, OrderStatus::SHIPPED->value, OrderStatus::DELIVERED->value], true);
    }

    /** The muted line of a locked order (a tooltip alone is not enough on a phone), or null. */
    public static function lockText(OrderModel $record): ?string
    {
        $lock = self::lock($record);

        return $lock === null ? null : __('orders.delivery_change.locked.'.$lock);
    }

    private static function lock(OrderModel $record): ?string
    {
        self::$locks ??= new WeakMap;

        return (self::$locks[$record] ??= [app(OrderDeliveryChanger::class)->lockReason((string) $record->id, OrderStatus::from((string) $record->status), self::unreconciled($record))])[0];
    }

    /** From the receipts the order page already read (PaymentReceiptDialog::view()): no query of its own. The save checks again, under its lock. */
    private static function unreconciled(OrderModel $record): bool
    {
        $view = PaymentReceiptDialog::view($record);

        return $view !== null && ! $view['payment']->isSettled() && ! $view['payment']->isVoided() && $view['status']->received()->isPositive();
    }

    // ---- the state ---------------------------------------------------------------------------------------------------------------------------

    /** The current delivery, as the form's state. */
    private static function currentState(OrderModel $record): array
    {
        $order = self::order($record);
        $changer = app(OrderDeliveryChanger::class);
        $kind = $changer->currentKind($order) ?? DeliveryChangeRequest::KIND_OFFICE;
        $place = OrderDeliveryChanger::currentSettlement($order);
        $pickup = $kind !== DeliveryChangeRequest::KIND_ADDRESS;
        $described = $pickup && $order->pickupPointReference() === null;

        return [
            'edit_revision' => $order->editRevision(),
            'expected_minor' => $order->shipping()->minorValue(),
            'kind' => $kind,
            'country' => $order->country(),
            'settlement_key' => self::settlementKey($order, $place),
            'city' => $place,
            'method_id' => $order->shippingMethodCode(),
            'postal_code' => $order->postalCode(),
            'region' => $order->region(),
            'address_line_1' => $order->addressLine1(),
            'address_line_2' => $order->addressLine2(),
            'point_id' => $pickup && ! $described ? DeliveryChangeRequest::KEEP_POINT : null,
            'manual' => $described,
            'point_text' => $described ? $order->pickupPointAddress() : null,
            'recipient_first_name' => $order->recipientFirstName(),
            'recipient_last_name' => $order->recipientLastName(),
            'phone' => PhoneNumbers::formatForDisplay($order->phone(), $order->country()),
            'clear_tracking' => false,
            'recalculate' => false,
            'override' => false,
            'override_price' => null,
            'override_reason' => null,
            'note' => null,
        ];
    }

    /** The key of the order's own place: the point's settlement, else the one settlement of that name (and postcode), else the text itself. */
    private static function settlementKey(Order $order, ?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }

        $fromPoint = DB::table('order_pickup_points as o')->join('shipping_pickup_points as p', 'p.id', '=', 'o.point_id')
            ->join('shipping_settlements as s', 's.id', '=', 'p.settlement_id')
            ->where('o.order_id', $order->id())->where('s.name', $name)->value('s.id');

        if ($fromPoint !== null) {
            return (string) $fromPoint;
        }

        $rows = DB::table('shipping_settlements')->where('name', $name)->limit(50)->get(['id', 'postcodes']);

        if ($rows->count() > 1 && $order->postalCode() !== null) {
            $rows = $rows->filter(static fn (object $row): bool => str_contains((string) $row->postcodes, '"'.$order->postalCode().'"'))->values();
        }

        return $rows->count() === 1 ? (string) $rows[0]->id : self::SETTLEMENT_TEXT.$name;
    }

    private static function settlementName(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        if (str_starts_with($key, self::SETTLEMENT_TEXT)) {
            return substr($key, strlen(self::SETTLEMENT_TEXT));
        }

        if (preg_match('/^\d{1,18}$/D', $key) === 1) {
            $name = DB::table('shipping_settlements')->where('id', (int) $key)->value('name');

            return $name === null ? null : (string) $name;
        }

        // `n:<name key>`: points with no settlement row, under the name the courier writes.
        return DB::table('shipping_pickup_points')->whereNull('settlement_id')->distinct()->pluck('settlement_name')
            ->first(static fn ($name): bool => 'n:'.BgPostcodes::normalise((string) $name) === $key);
    }

    /** Settlement data exists for Bulgaria only; anywhere else the place is typed. */
    private static function hasSettlements(?string $country): bool
    {
        return $country === 'BG' && DB::table('shipping_settlements')->exists();
    }

    private static function place(Get $get): ?string
    {
        return self::hasSettlements($get('country'))
            ? self::settlementName($get('settlement_key'))
            : (trim((string) $get('city')) === '' ? null : trim((string) $get('city')));
    }

    /** The key PickupPointLists::points() takes: a settlement's id, else the `n:` key of the name (points with no settlement row). */
    private static function pointsKey(Get $get): ?string
    {
        $key = (string) $get('settlement_key');

        if (self::hasSettlements($get('country')) && $key !== '' && ! str_starts_with($key, self::SETTLEMENT_TEXT)) {
            return $key;
        }

        $name = self::place($get);

        return $name === null ? null : 'n:'.BgPostcodes::normalise($name);
    }

    private static function isPickup(Get $get): bool
    {
        return $get('kind') !== DeliveryChangeRequest::KIND_ADDRESS;
    }

    /** The courier whose list the chosen method offers (checkout's own rule), for a pick-up kind. */
    private static function picker(Get $get): ?string
    {
        return self::isPickup($get) ? app(PickupPointChoice::class)->pickerCarrier(self::text($get('method_id'))) : null;
    }

    /** May the order's own point be kept: the same method, kind and place. */
    private static function canKeepPoint(Get $get, Order $order): bool
    {
        return self::isPickup($get) && $order->pickupPointReference() !== null
            && self::text($get('method_id')) === $order->shippingMethodCode()
            && app(OrderDeliveryChanger::class)->isCurrentKind($order, (string) $get('kind'))
            && self::place($get) === $order->settlement();
    }

    private static function showsList(Get $get, Order $order): bool
    {
        return self::isPickup($get) && (self::picker($get) !== null ? ! $get('manual') : self::canKeepPoint($get, $order));
    }

    private static function showsDescription(Get $get, Order $order): bool
    {
        return self::isPickup($get) && filled($get('method_id')) && ! self::showsList($get, $order);
    }

    private static function text(mixed $value): ?string
    {
        return $value === null || trim((string) $value) === '' ? null : trim((string) $value);
    }

    private static function mayOverridePrice(): bool
    {
        return OrderResource::staffHasPermission(Permission::ORDER_DISCOUNT);
    }

    /** «Преизчисли цената» prices the order's OWN method and kind, so it is offered only while those stand and no manual price is on. */
    private static function mayRecalculate(Get $get, Order $order): bool
    {
        return $order->shippingMethodCode() !== null
            && self::text($get('method_id')) === $order->shippingMethodCode()
            && app(OrderDeliveryChanger::class)->isCurrentKind($order, (string) $get('kind'))
            && ! (self::mayOverridePrice() && $get('override'));
    }

    // ---- the form ----------------------------------------------------------------------------------------------------------------------------

    private static function schema(OrderModel $record): array
    {
        $order = self::order($record);
        $methods = [];
        // One offer calculation per destination and request.
        $offered = static function (Get $get) use ($order, &$methods): array {
            $key = [(string) $get('kind'), self::text($get('country')), self::place($get), $get('kind') === DeliveryChangeRequest::KIND_ADDRESS ? self::text($get('postal_code')) : null];

            return $methods[json_encode($key)] ??= app(OrderDeliveryChanger::class)->offeredMethods($order, ...$key);
        };
        $street = static fn (Get $get): bool => ! self::isPickup($get);
        $kindLabel = static fn (Get $get): string => __('orders.delivery_change.fields.'.($get('kind') === DeliveryChangeRequest::KIND_LOCKER ? 'locker' : 'office'));
        $courierOf = static fn (MethodQuote $quote): ?string => app(CourierDirectory::class)->displayName($quote->courier);
        $overriding = static fn (Get $get): bool => self::mayOverridePrice() && (bool) $get('override');
        $priceInvalid = __('orders.delivery_change.refused.price_invalid');
        $manualNow = (bool) $record->shipping_price_is_manual;

        return [
            Hidden::make('edit_revision'),
            Hidden::make('expected_minor'),
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                Select::make('kind')
                    ->label(__('orders.delivery_change.fields.kind'))
                    ->options([
                        DeliveryChangeRequest::KIND_ADDRESS => __('orders.delivery_change.kinds.address'),
                        DeliveryChangeRequest::KIND_OFFICE => __('orders.delivery_change.kinds.office'),
                        DeliveryChangeRequest::KIND_LOCKER => __('orders.delivery_change.kinds.locker'),
                    ])
                    ->required()
                    ->selectablePlaceholder(false)
                    ->live()
                    ->afterStateUpdated(function (Set $set, Get $get) use ($order): void {
                        self::clearMethod($set);
                        self::refreshExpected($get, $set, $order);
                    }),
                Select::make('country')
                    ->label(__('orders.fields.country'))
                    ->options(fn (): array => CountryNames::forLocale(app(StoreLocale::class)->current()))
                    ->searchable()
                    ->required()
                    ->rule(new KnownCountryCode('delivery.country.invalid'))
                    ->live()
                    ->afterStateUpdated(function (Set $set, Get $get) use ($order): void {
                        self::clearMethod($set);
                        $set('settlement_key', null);
                        $set('city', null);
                        self::refreshExpected($get, $set, $order);
                    }),
                Select::make('settlement_key')
                    ->label(__('orders.fields.settlement'))
                    ->searchable()
                    ->required()
                    ->visible(fn (Get $get): bool => self::hasSettlements($get('country')))
                    ->getSearchResultsUsing(fn (string $search, Get $get): array => self::searchSettlements($search, self::picker($get), (string) $get('kind')))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => self::settlementName((string) $value))
                    ->live()
                    ->afterStateUpdated(function (Set $set, Get $get, mixed $state) use ($order, $offered): void {
                        $set('point_id', null);

                        // A new place keeps the method only when it is still offered there.
                        if (! in_array(self::text($get('method_id')), array_map(static fn (MethodQuote $quote): string => $quote->methodId, $offered($get)), true)) {
                            $set('method_id', null);
                        }

                        if (! self::isPickup($get) && preg_match('/^\d{1,18}$/D', (string) $state) === 1) {
                            self::fillFromSettlement($set, (int) $state);
                        }

                        self::refreshExpected($get, $set, $order);
                    }),
                TextInput::make('city')
                    ->label(__('orders.fields.settlement'))
                    ->required()
                    ->maxLength(255)
                    ->rule(new PlainText)
                    ->visible(fn (Get $get): bool => ! self::hasSettlements($get('country')))
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Set $set, Get $get) use ($order): void {
                        $set('point_id', null);
                        self::refreshExpected($get, $set, $order);
                    }),
                Select::make('method_id')
                    ->label(__('orders.delivery_change.fields.method'))
                    ->options(function (Get $get) use ($order, $offered, $courierOf): array {
                        $options = [];
                        $kept = app(OrderDeliveryChanger::class)->isCurrentKind($order, (string) $get('kind')) ? $order->shippingMethodCode() : null;

                        foreach ($offered($get) as $quote) {
                            // The order's own method keeps the order's own price.
                            $price = $quote->methodId === $kept ? $order->shipping() : Money::fromMinorUnits((int) $quote->amountMinor, $order->currency());
                            $courier = $courierOf($quote);
                            $options[$quote->methodId] = ($courier === null ? '' : $courier.' — ').$quote->name.' ('.self::money($price).')';
                        }

                        $current = $order->shippingMethodCode();

                        if ($current !== null && self::text($get('method_id')) === $current) {
                            $options[$current] ??= $order->shippingMethodName().' ('.self::money($order->shipping()).')';
                        }

                        return $options;
                    })
                    ->live()
                    ->afterStateUpdated(function (Set $set, Get $get) use ($order): void {
                        $set('point_id', null);
                        $set('manual', false);
                        $carrier = self::picker($get);
                        $key = (string) $get('settlement_key');

                        // A place the courier has no point of this kind in is cleared.
                        if ($carrier !== null && $key !== '' && (app(PickupPointLists::class)->points($carrier, (string) $get('kind'), $key) ?? []) === []) {
                            self::refreshExpected($get, $set, $order);
                            $set('settlement_key', null);

                            return;
                        }

                        self::refreshExpected($get, $set, $order);
                    }),
                Text::make(__('orders.delivery_change.refused.no_method'))
                    ->color('warning')
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => self::place($get) !== null && $offered($get) === []),
                TextInput::make('postal_code')
                    ->label(__('orders.fields.postal_code'))
                    ->maxLength(32)
                    ->rule(new PlainText)
                    // VAL-3b: the one postcode rule, in the country the form shows; the order's own postcode left as it is is not refused (an old order keeps what it holds)
                    ->rule(static fn (Get $get): \Closure => static function (string $attribute, mixed $value, \Closure $fail) use ($get, $order): void {
                        if (is_string($value) && trim($value) === trim((string) $order->postalCode())) {
                            return;
                        }

                        ValidPostalCode::forCountry(self::text($get('country')))->validate($attribute, $value, $fail);
                    })
                    ->visible($street)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (Set $set, Get $get) => self::refreshExpected($get, $set, $order)),
                TextInput::make('region')->label(__('orders.fields.region'))->maxLength(100)->rule(new PlainText)->visible($street),
                TextInput::make('address_line_1')->label(__('orders.fields.address_line_1'))->required()->maxLength(255)->rule(new PlainText)->visible($street),
                TextInput::make('address_line_2')->label(__('orders.fields.address_line_2'))->maxLength(255)->rule(new PlainText)->visible($street),
                Select::make('point_id')
                    ->label($kindLabel)
                    ->searchable()
                    ->optionsLimit(PickupPointLists::MAX_POINTS + 1)
                    ->options(fn (Get $get): array => self::pointOptions($get, $order))
                    ->visible(fn (Get $get): bool => self::showsList($get, $order)),
                Toggle::make('manual')
                    ->label(__('orders.delivery_change.fields.manual'))
                    ->inline(false)
                    ->live()
                    ->visible(fn (Get $get): bool => self::picker($get) !== null),
                TextInput::make('point_text')
                    ->label(__('orders.delivery_change.fields.point_text'))
                    ->required()
                    ->maxLength(255)
                    ->rule(new PlainText)
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => self::showsDescription($get, $order)),
                Text::make(__('orders.delivery_change.no_one_click'))
                    ->color('warning')
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => self::showsDescription($get, $order)),
                TextInput::make('recipient_first_name')->label(__('orders.fields.recipient_first_name'))->required()->maxLength(100)->rule(new PlainText),
                TextInput::make('recipient_last_name')->label(__('orders.fields.recipient_last_name'))->required()->maxLength(100)->rule(new PlainText),
                TextInput::make('phone')
                    ->label(__('orders.fields.phone'))
                    ->required()
                    ->maxLength(PhoneNumbers::MAX_RAW_LENGTH)
                    ->rule(new PlainText)
                    ->rule(static fn (Get $get): ValidPhone => ValidPhone::forCountry($get('country'))),
                Text::make(__('orders.delivery_change.tracking_warning', ['number' => (string) $record->tracking_number]))
                    ->color('warning')
                    ->columnSpanFull()
                    ->visible(filled($record->tracking_number)),
                Toggle::make('clear_tracking')
                    ->label(__('orders.delivery_change.fields.clear_tracking'))
                    ->columnSpanFull()
                    ->visible(function (Get $get) use ($record, $order, $offered): bool {
                        if (blank($record->tracking_number)) {
                            return false;
                        }

                        foreach ($offered($get) as $quote) {
                            if ($quote->methodId === self::text($get('method_id'))) {
                                return $quote->methodId !== $order->shippingMethodCode() && $quote->courier !== $order->shippingCourier();
                            }
                        }

                        return false;
                    }),
                Toggle::make('recalculate')
                    ->label(__('orders.delivery_change.fields.recalculate'))
                    ->columnSpanFull()
                    ->live()
                    ->visible(fn (Get $get): bool => self::mayRecalculate($get, $order))
                    ->afterStateUpdated(fn (Set $set, Get $get) => self::refreshExpected($get, $set, $order)),
                Toggle::make('override')
                    ->label(__('orders.delivery_change.fields.override'))
                    ->columnSpanFull()
                    ->live()
                    ->visible(fn (): bool => self::mayOverridePrice())
                    ->afterStateUpdated(function (Set $set, Get $get, mixed $state) use ($order): void {
                        // Opens filled with the current price. One or the other: a manual price turns the recalculation off.
                        if ($state) {
                            $set('override_price', $order->shipping()->decimalValue());
                            $set('recalculate', false);
                        }

                        self::refreshExpected($get, $set, $order);
                    }),
                TextInput::make('override_price')
                    ->label(__('orders.delivery_change.fields.override_price'))
                    ->suffix($order->currency()->code())
                    ->inputMode('decimal')
                    ->required()
                    ->validationMessages(['required' => $priceInvalid])
                    ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($order, $priceInvalid): void {
                        if (MoneyInput::parse((string) $value, $order->currency()) === null) {
                            $fail($priceInvalid);
                        }
                    })
                    ->live(onBlur: true)
                    ->visible($overriding),
                TextInput::make('override_reason')
                    ->label(__('orders.delivery_change.fields.override_reason'))
                    ->required()
                    ->validationMessages(['required' => __('orders.delivery_change.refused.price_reason_required')])
                    ->maxLength(OrderDeliveryChanger::REASON_MAX_LENGTH)
                    ->rule(new PlainText)
                    ->visible($overriding),
                Textarea::make('note')->label(__('orders.delivery_change.fields.note'))->rows(2)->maxLength(StaffText::NOTE_MAX)->rule(new PlainMultilineText)->columnSpanFull(),
                Text::make(fn (Get $get): HtmlString => self::preview($get, $order, $manualNow))->columnSpanFull(),
            ]),
        ];
    }

    private static function clearMethod(Set $set): void
    {
        $set('method_id', null);
        $set('point_id', null);
        $set('manual', false);
    }

    private static function fillFromSettlement(Set $set, int $id): void
    {
        $row = DB::table('shipping_settlements')->where('id', $id)->first(['postcodes', 'region_code']);

        if ($row === null) {
            return;
        }

        $postcodes = json_decode((string) $row->postcodes, true);
        $set('postal_code', is_array($postcodes) && $postcodes !== [] ? (string) reset($postcodes) : null);
        $set('region', (string) $row->region_code === '' ? null : BgRegions::name((string) $row->region_code));
    }

    /** Checkout's two steps: every settlement before a courier is picked, then that courier's places for the kind. */
    private static function searchSettlements(string $search, ?string $carrier, string $kind): array
    {
        $lists = app(PickupPointLists::class);
        $items = ($carrier === null ? null : $lists->settlements($carrier, $kind, $search)) ?? $lists->settlements(null, 'address', $search) ?? [];
        $options = [];

        foreach ($items as $item) {
            $options[$item['id']] = $item['name'].($item['region'] === null ? '' : ' ('.$item['region'].')').($item['postcode'] === null ? '' : ' · '.$item['postcode']);
        }

        return $options;
    }

    /** @return array<int|string, string> */
    private static function pointOptions(Get $get, Order $order): array
    {
        $options = [];
        $keep = self::canKeepPoint($get, $order);

        if ($keep) {
            $options[DeliveryChangeRequest::KEEP_POINT] = ($order->pickupPointName() ?? __('orders.fields.pickup_point_reference')).' (№ '.$order->pickupPointReference().')';
        }

        $carrier = self::picker($get);
        $key = self::pointsKey($get);

        if ($carrier !== null && $key !== null) {
            foreach (app(PickupPointLists::class)->points($carrier, (string) $get('kind'), $key) ?? [] as $point) {
                if (! $keep || $point['ref'] !== $order->pickupPointReference()) {
                    $options[$point['id']] = $point['name'].' — '.$point['address'];
                }
            }
        }

        return $options;
    }

    private static function money(Money $money): string
    {
        return app(PriceDisplayFormatter::class)->format($money->decimalValue(), $money->currency());
    }

    private static function requestFrom(array $data): DeliveryChangeRequest
    {
        $kind = (string) ($data['kind'] ?? '');
        $pickup = $kind !== DeliveryChangeRequest::KIND_ADDRESS;
        $country = self::text($data['country'] ?? null);
        $manual = (bool) ($data['manual'] ?? false);
        $point = $manual ? null : self::text($data['point_id'] ?? null);
        $phone = (string) ($data['phone'] ?? '');

        return new DeliveryChangeRequest(
            kind: $kind,
            recipientFirstName: trim((string) ($data['recipient_first_name'] ?? '')),
            recipientLastName: trim((string) ($data['recipient_last_name'] ?? '')),
            phone: PhoneNumbers::e164($phone, $country) ?? trim($phone),
            country: $country,
            settlement: self::hasSettlements($country) ? self::settlementName(self::text($data['settlement_key'] ?? null)) : self::text($data['city'] ?? null),
            postalCode: $pickup ? null : self::text($data['postal_code'] ?? null),
            region: $pickup ? null : self::text($data['region'] ?? null),
            addressLine1: $pickup ? null : self::text($data['address_line_1'] ?? null),
            addressLine2: $pickup ? null : self::text($data['address_line_2'] ?? null),
            methodId: self::text($data['method_id'] ?? null),
            pointId: $pickup ? $point : null,
            // A hidden field is not dehydrated, so a text is here only when the description was shown.
            describedPoint: $pickup && $point === null ? self::text($data['point_text'] ?? null) : null,
            clearTrackingNumber: (bool) ($data['clear_tracking'] ?? false),
            note: self::text($data['note'] ?? null),
            // Hidden fields are not dehydrated: these are here only while the toggle is on and the staff may use it.
            overridePrice: ($data['override'] ?? false) ? (string) ($data['override_price'] ?? '') : null,
            overrideReason: self::text($data['override_reason'] ?? null),
            recalculate: (bool) ($data['recalculate'] ?? false),
        );
    }

    /** The request as far as the price needs it (the preview and the previewed price). */
    private static function priceRequest(Get $get, Order $order, ?string $overridePrice = null): DeliveryChangeRequest
    {
        return new DeliveryChangeRequest(
            kind: (string) $get('kind'),
            recipientFirstName: '-',
            recipientLastName: '-',
            phone: '-',
            country: self::text($get('country')),
            settlement: self::place($get),
            postalCode: self::isPickup($get) ? null : self::text($get('postal_code')),
            methodId: self::text($get('method_id')),
            overridePrice: $overridePrice,
            recalculate: $overridePrice === null && $get('recalculate') && self::mayRecalculate($get, $order),
        );
    }

    /** `expected_minor` is always the COMPUTED price; with a manual price the submit expects the typed amount instead. */
    private static function refreshExpected(Get $get, Set $set, Order $order): void
    {
        try {
            $set('expected_minor', app(OrderDeliveryChanger::class)->plan($order, self::priceRequest($get, $order))->shipping->minorValue());
        } catch (DeliveryChangeRefusedException) {
            // Nothing to expect yet: the submit says what is missing.
        }
    }

    private static function preview(Get $get, Order $order, bool $manualNow): HtmlString
    {
        if ($get('method_id') === null && $order->shippingMethodCode() !== null) {
            return new HtmlString('<span data-delivery-preview>'.e(__('orders.delivery_change.refused.method_required')).'</span>');
        }

        $override = self::mayOverridePrice() && $get('override') ? (string) $get('override_price') : null;

        try {
            $plan = app(OrderDeliveryChanger::class)->plan($order, self::priceRequest($get, $order, $override));
        } catch (DeliveryChangeRefusedException $e) {
            return new HtmlString('<span data-delivery-preview>'.e(__('orders.delivery_change.refused.'.$e->reason)).'</span>');
        }

        $signed = static function (int $difference) use ($order): string {
            return ($difference > 0 ? '+' : ($difference < 0 ? '−' : '')).self::money(Money::fromMinorUnits(abs($difference), $order->currency()));
        };

        if ($plan->computed !== null) {
            $lines = [
                __('orders.delivery_change.preview.computed', ['price' => self::money($plan->computed)]),
                __('orders.delivery_change.preview.manual', [
                    'price' => self::money($plan->shipping),
                    'difference' => $signed($plan->shipping->minorValue() - $plan->computed->minorValue()),
                ]),
            ];
        } else {
            $lines = [__('orders.delivery_change.preview.shipping', [
                'old' => self::money($order->shipping()),
                'new' => self::money($plan->shipping),
                'difference' => $signed($plan->shipping->minorValue() - $order->shipping()->minorValue()),
            ])];

            // A quote means the method or the kind changed: the price is calculated again, so a manual one goes.
            if ($manualNow && $plan->quote !== null) {
                $lines[] = __('orders.delivery_change.preview.manual_dropped');
            }
        }

        $lines[] = __('orders.delivery_change.preview.total', ['old' => self::money($order->total()), 'new' => self::money($plan->total)]);

        $payments = app(PaymentRepository::class)->findByOrderId((string) $order->id());
        $settled = OrderDeliveryBalance::settledPayment($payments);

        if ($settled !== null) {
            array_push($lines, ...self::settledPreview($get, $settled, $plan->total));
        } else {
            $open = OrderPayments::open($payments);

            if ($plan->total->equals($order->total())) {
                $lines[] = __('orders.delivery_change.preview.unchanged');
            } elseif (($owing = OrderPayments::current($open)) !== null) {
                $rules = app(PaymentMethodRules::class);
                $kind = $rules->recordsBankReceipts($owing->method()) ? 'bank' : ($rules->collectedOnDelivery($owing->method()) ? 'cod' : null);

                if ($kind !== null) {
                    $lines[] = __('orders.delivery_change.preview.'.$kind, ['old' => self::money($order->total()), 'new' => self::money($plan->total)]);
                }
            }
        }

        return new HtmlString('<span data-delivery-preview>'.implode('<br>', array_map('e', $lines)).'</span>');
    }

    /**
     * A paid order: the payment stays; what is owed either way, and that a courier who makes our vouchers will not collect an extra amount.
     *
     * @return list<string>
     */
    private static function settledPreview(Get $get, Payment $settled, Money $total): array
    {
        $balances = app(OrderDeliveryBalance::class);
        $balance = $balances->against($settled, $total);

        if ($balance === null) {
            return [__('orders.delivery_change.preview.unchanged')];
        }

        $lines = [$balances->sentence($balance)];
        $carrier = self::picker($get);

        if ($balance['kind'] === OrderDeliveryBalance::OWES && ! app(PaymentMethodRules::class)->collectedOnDelivery($settled->method())
            && $carrier !== null && app()->bound(CarrierRegistration::vouchersKey($carrier))) {
            $lines[] = __('orders.delivery_change.preview.parcel_collects_nothing', ['courier' => app(CourierDirectory::class)->displayName($carrier) ?? $carrier]);
        }

        return $lines;
    }

    // ---- the submit --------------------------------------------------------------------------------------------------------------------------

    private static function submit(array $data, OrderModel $record, $livewire, Action $action): void
    {
        $refuse = static function (string $body) use ($action): void {
            Notification::make()->title(__('orders.actions.refused_title'))->body($body)->danger()->send();
        };

        $mayOverride = self::mayOverridePrice();

        // The raw state: the fields of a staff member without the permission are hidden, so $data would drop a manual price silently.
        if (! $mayOverride && ($livewire->mountedActions[array_key_last($livewire->mountedActions)]['data']['override'] ?? false)) {
            $refuse(__('orders.delivery_change.refused.price_not_allowed'));
            $action->halt();
        }

        try {
            $request = self::requestFrom($data);
            $manual = $request->overridePrice === null ? null : MoneyInput::parse($request->overridePrice, self::order($record)->currency());

            app(OrderDeliveryChanger::class)->change(
                (string) $record->id,
                (int) ($data['edit_revision'] ?? -1),
                $manual?->minorValue() ?? (int) ($data['expected_minor'] ?? -1),
                $request,
                new DateTimeImmutable,
                $mayOverride,
            );
        } catch (DeliveryChangeRefusedException $e) {
            if ($e->reason === DeliveryChangeRefusedException::PRICE_CHANGED && $e->price !== null) {
                $refuse(__('orders.delivery_change.refused.price_changed', ['price' => self::money($e->price)]));
                // The new price is now the one seen: saving again accepts it.
                $livewire->mountedActions[array_key_last($livewire->mountedActions)]['data']['expected_minor'] = $e->price->minorValue();
                $action->halt();
            }

            $refuse($e->reason === DeliveryChangeRefusedException::POINT_UNAVAILABLE
                ? __('checkout.pickup.unavailable_choice')
                : __('orders.delivery_change.refused.'.$e->reason));
            $action->halt();
        } catch (StaleOrderEditException $e) {
            $refuse(__('orders.delivery_change.refused.stale', ['id' => $record->id]));

            return;
        } catch (OrderNotEditableException) {
            $refuse(__('orders.delivery_change.refused.not_editable'));

            return;
        } catch (InvalidArgumentException) {
            $refuse(__('orders.actions.generic_refusal_body', ['id' => $record->id]));
            $action->halt();
        }

        Notification::make()->title(__('orders.delivery_change.done', ['id' => $record->id]))->success()->send();
        $livewire->redirect(OrderResource::getUrl('view', ['record' => $record->id]));
    }

    private static function order(OrderModel $record): Order
    {
        return app(OrderRepository::class)->findById((string) $record->id) ?? throw new InvalidArgumentException('The order does not exist.');
    }
}
